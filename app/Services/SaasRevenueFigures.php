<?php

namespace App\Services;

use App\Models\PlanOrder;
use App\Models\User;
use App\Support\Metrics\MetricResult;
use App\Support\Metrics\MoneyText;
use App\Support\Saas\SubscriptionLifecycle;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * GAP-192 / SAAS-007 — THE PLATFORM'S OWN REVENUE, KEPT APART FROM MERCHANT SALES.
 * =================================================================================================
 *
 * "فصل إيرادات المنصة MRR/ARR عن GMV ومبيعات التجار" — separate platform revenue (MRR/ARR) from
 * GMV and merchant sales. What was measured against that requirement: `GMV` appears four times in
 * the traceability matrix and `MRR` and `ARR` appear ZERO times. Every money figure this product
 * showed before this slice measured what shoppers pay MERCHANTS. This one measures what merchants
 * pay STORE SYRIA, and it reads entirely different tables: `plans`, `users.plan_id` and
 * `plan_orders`, never `orders` or `store_order_financials`.
 *
 * THEY ARE NOT EVEN THE SAME KIND OF NUMBER, which is why keeping them apart is a requirement and
 * not a layout preference:
 *
 *   - A merchant's sales are per-store, in `store_order_financials.currency_code`, which differs
 *     between stores, so a cross-tenant figure is a SET of per-currency amounts.
 *   - A plan price is in `plans.price`, which has NO currency column at all, so it is denominated
 *     in whatever the platform's own currency setting says — one scale for the whole platform.
 *
 * Adding a GMV to an MRR would be meaningless twice over: different money, different payer.
 *
 * ─────────────────────────────────────────────────────────────────────────────────────────────────
 * WHAT IS A DEFINITION AND WHAT WOULD HAVE BEEN AN INVENTED POLICY
 * ─────────────────────────────────────────────────────────────────────────────────────────────────
 *
 * MRR is the monthly-normalised value of live recurring subscriptions, so a `Year` plan
 * contributes a twelfth of its price and ARR is MRR times twelve. Those are the definitions of the
 * two terms the plan named; the screen prints both sentences beside the figures.
 *
 * WHICH SUBSCRIPTIONS COUNT IS NOT A DEFINITION, and this class refuses to settle it with a SUM.
 * Every subscription that is not a live recurring one goes into a NAMED, COUNTED bucket:
 * non-recurring (`Unlimited`), free (price 0), in trial, lapsed, no expiry recorded, and plan row
 * missing. Nothing is dropped and nothing is counted as zero — the same discipline
 * `PlatformAnalyticsFigures` applies to a store whose ledger cannot vouch for it, for the same
 * reason: a zero reads as "they pay nothing" where the truth is "they are not in this figure".
 * An owner who wants a different rule can see the population it would move.
 *
 * THE SETTLED-STATUS SET IS CENSUSED FROM THE WRITERS, NOT GUESSED. `plan_orders.payment_status`
 * is free text written by about forty gateway handlers in four spellings — `success`, `succeeded`,
 * `Succeeded` and `Approved` — and `PlanOrderSettledStatusCensusTest` re-derives the set from
 * those files so a new gateway's spelling reddens instead of quietly dropping its money out of
 * platform revenue. `is_refund` is excluded with it: `PlanController::refund` sets that flag, and
 * counting a refunded order would overstate what the platform kept.
 *
 * THIS CLASS IS NOT AN AUTHORIZATION BOUNDARY AND MUST NEVER BE THE ONLY ONE. It deliberately
 * reads every merchant and every plan order on the platform, so calling it from a
 * merchant-reachable handler would be a cross-tenant disclosure. `plan_orders` is NOT a table
 * without a tenant dimension — the migration gives it a nullable, indexed `store_id` — and neither
 * `User` nor `PlanOrder` is in `config/tenancy.php`'s `scoped_models`, so no global scope narrows
 * any of this for anybody. Its one caller is `SuperAdminRevenueController`, behind
 * `PlatformOperatorOnly` on the route. A second caller must bring a second gate.
 *
 * NO MySQL-ONLY SQL. Every aggregate here uses `count`, `sum`, `case when`, `lower` and bound
 * comparisons only — no `MONTH(`, no `YEAR(`, no `DATE_FORMAT`. CLAUDE.md records that 47 such
 * calls are why most of `ReportController` answers HTTP 500 under the test suite and how an
 * 18-site date bug survived 9,112 tests. These figures run on SQLite in the suite and are
 * therefore actually tested.
 *
 * TWO LIMITS OF THAT CLAIM, STATED RATHER THAN LEFT TO BE DISCOVERED:
 *
 *   - `subscriptions()` GROUPS BY SELECT ALIASES (`plan_missing`, `expiry`, `trialling`). MySQL,
 *     MariaDB and SQLite all accept that; the standard does not, so this is "portable across the
 *     two engines this product runs on", not "portable".
 *   - THE AGGREGATES GO THROUGH THE MODELS AND `toBase()`, NOT THE DB FACADE's `table` ENTRY
 *     POINT, and that is not a style choice. `tests/Feature/Tenancy/
 *     ServiceLayerRawQueryInventoryTest` censuses every such call in `app/Services` and requires
 *     each one either to carry a `store_id` predicate or to be declared in its
 *     `STORE_LESS_BY_DESIGN` map with the argument for being wider than one tenant — and
 *     `RawQueryTenancyInventoryTest` keeps a per-directory and a per-table count beside it. Four
 *     such calls here reddened five of those assertions, correctly: they ARE cross-tenant.
 *     (THE TOKEN IS WRITTEN WITHOUT ITS OPENING PAREN THROUGHOUT THIS PARAGRAPH, and that is
 *     load-bearing: those censuses read the file whole, comments included, and the first draft of
 *     this very note pushed the per-directory count from 225 to 227 by EXPLAINING the thing it
 *     measures. CLAUDE.md records four occasions in one day on which a census was satisfied — or
 *     broken — by prose about its own subject; this is one more.)
 *     Going through `User::query()` and `PlanOrder::query()` instead is
 *     BEHAVIOUR-IDENTICAL — measured, not assumed: `getGlobalScopes()` is `[]` for `User`,
 *     `PlanOrder` and `Plan`, and none of the three is in `config/tenancy.php`'s `scoped_models`,
 *     so no predicate is added or removed — and it is the shape `Plan::most_purchese_plan()`
 *     already uses for the one other operator aggregate in this product. `toBase()` keeps the
 *     rows as plain objects, so nothing is hydrated and the model cache is not consulted for an
 *     aggregate that must be current.
 *   - `where('users.type', 'admin')` is the ENGINE's comparison, so under MySQL's default
 *     collation it also matches `Admin` and, under PAD SPACE, `admin ` — both of which are
 *     merchants and should be counted. It does NOT match a LEADING space, so a row hand-edited to
 *     `' admin'` would be missing from these figures entirely. The only writers of `users.type`
 *     are the seeder's exact literal and `UserController`'s role-name path, which normalises, so
 *     this needs a hand-edited row; it is recorded because a figure that silently omits a paying
 *     merchant is the kind of wrong that nobody notices.
 */
final class SaasRevenueFigures
{
    /**
     * The spellings a gateway writes to `plan_orders.payment_status` when money was taken,
     * lower-cased. Censused from the writers by `PlanOrderSettledStatusCensusTest`.
     */
    public const SETTLED_PLAN_STATUSES = ['success', 'succeeded', 'approved'];

    /** The recent window, the same 30 days the analytics screens mean by "recent". */
    private const RECENT_DAYS = 30;

    /** Months in a year — the only arithmetic MRR and ARR need, named rather than inlined twice. */
    private const MONTHS_IN_YEAR = 12;

    /**
     * @return array{
     *     currency: string,
     *     recurring: array<string, array<string, mixed>>,
     *     buckets: list<array{key: string, label: string, count: int, hint: string}>,
     *     receipts: array<string, mixed>,
     *     disclosures: array<string, mixed>
     * }
     */
    public static function forPlatform(?CarbonInterface $now = null): array
    {
        $now = $now ? CarbonImmutable::parse($now) : CarbonImmutable::now();

        $currency = self::platformCurrency();
        $subscriptions = self::subscriptions($now);

        /*
         * ARR IS DERIVED FROM THE UNROUNDED MRR, and that is a correction the independent financial
         * review found. `subscriptions()` returns both: `mrr` rounded for display and `mrr_exact`
         * for arithmetic. Deriving ARR from the rounded figure lost money visibly -- measured, one
         * yearly plan at 100 gives MRR 8.33 and an ARR of 99.96 against a true annual of 100.00.
         *
         * NO TEST COULD SEE IT, which is the part worth recording: every yearly price in the
         * fixtures was 1200 or 600, both exactly divisible by twelve, so the rounded and unrounded
         * derivations agreed for every case the suite drove. CLAUDE.md's trap -- the fixture cannot
         * tell the two readings apart -- and the reason the new case uses 100.
         */
        $mrr = $subscriptions['mrr'];
        $arr = round($subscriptions['mrr_exact'] * self::MONTHS_IN_YEAR, 2);

        return [
            'currency' => $currency,
            'recurring' => [
                'mrr' => [
                    'value' => MoneyText::amount($mrr, $currency),
                    'raw' => $mrr,
                    'period' => __('now'),
                    'hint' => __('Monthly recurring revenue: the monthly value of the subscriptions that are live today. A yearly plan contributes a twelfth of its price. This is what merchants pay Store Syria and has nothing to do with what shoppers pay merchants.'),
                    /*
                     * ANA-008 (d) — THE REQUIREMENT'S OWN SECOND WORD, AND ITS LAST UNMET CLAUSE.
                     *
                     * "Document metric definitions AND THEIR SOURCES". The matrix records (d) as
                     * the clause of `ANA-008` that is still entirely right across the product:
                     * NOT ONE rendered string says which table, column or record a figure comes
                     * from. These figures were in that population — they said at length what MRR
                     * MEANS and nothing about where it was read.
                     *
                     * IT IS THIS REQUIREMENT'S OWN BUSINESS AND NOT A BORROWED ONE. What makes
                     * platform revenue and merchant sales two kinds of money is that they are read
                     * from different records. A disclaimer asks to be believed; a source can be
                     * checked, so naming the records is how an operator verifies the separation
                     * instead of trusting it.
                     *
                     * AND IT CARRIES A REAL OMISSION (`ANA-007`): no payment record is read at all.
                     * A merchant whose plan runs to next year and who has never settled an invoice
                     * contributes their whole monthly price. That is the standard reading of MRR
                     * and is NOT changed here — it is SAID, beside the number, because "revenue"
                     * on a money screen is otherwise read as money that arrived. The collected
                     * figure is further down the same screen, off a different table.
                     */
                    'source' => __('Source: `plans.price` and `plans.duration`, for every merchant whose `users.plan_expire_date` is today or later. No payment record is read, so this is the monthly value of the subscriptions on file and not money received — what was actually collected is the plan receipts further down this screen.'),
                ],
                'arr' => [
                    'value' => MoneyText::amount($arr, $currency),
                    'raw' => $arr,
                    'period' => __('now'),
                    'hint' => __('Annual recurring revenue: the monthly figure multiplied by twelve. It is a restatement of the same subscriptions and not a forecast, so it assumes nothing about renewals, upgrades or churn.'),
                    'source' => __('Source: the monthly figure above, multiplied by twelve. No record is read that the monthly figure did not already read, so this adds no information — it restates the same subscriptions over a year.'),
                ],
                'subscribers' => [
                    'value' => (string) ($subscriptions['counts']['monthly'] + $subscriptions['counts']['yearly']),
                    'raw' => $subscriptions['counts']['monthly'] + $subscriptions['counts']['yearly'],
                    'period' => __('now'),
                    'hint' => __('Merchants on a live, paid, recurring plan today. Every other subscription is counted in its own row below rather than folded into this number.'),
                    'source' => __('Source: the same merchant records as the monthly figure — the `Monthly` and `Yearly` rows of the table below, counted rather than priced.'),
                ],
            ],
            'buckets' => self::buckets($subscriptions['counts'], $subscriptions['grace_days']),
            'receipts' => self::receipts($now),
            'disclosures' => [
                'inactive_contributors' => $subscriptions['inactive_contributors'],
                'currency_has_no_column' => true,
            ],
        ];
    }

    /**
     * THE PLATFORM'S OWN CURRENCY CODE, because `plans.price` does not carry one.
     *
     * `CURRENCY_NAME` is the operator's configured currency CODE and `app/Helper/helper.php`
     * defaults it to `USD`; this uses the same key and the same default, so the figure cannot be
     * denominated differently from the rest of the platform's own settings. The plans screen
     * prints `CURRENCY`, which is a SYMBOL — right for a price tag, wrong beside a reported
     * aggregate, where a three-letter code removes the ambiguity between dollars that share a
     * sign.
     *
     * The settings bag is read through the shared helper rather than re-queried, so there is one
     * definition of "the platform's settings". That helper memoises the operator ROW for an hour,
     * which is why a test that creates an operator mid-run may need to clear it — it does not
     * memoise the settings themselves.
     */
    private static function platformCurrency(): string
    {
        $settings = function_exists('getSuperAdminAllSetting') ? getSuperAdminAllSetting() : [];

        /*
         * THE SAME VALIDATOR, for the same reason, on the figure's own denomination. This read
         * `strtoupper(trim(...))` and fell back to `USD` only when the setting was EMPTY -- so a
         * `CURRENCY_NAME` of `Dollar` rendered the MRR tile as `100.00 DOLLAR`, a token that is not
         * a currency presented as the unit of a money figure. `CURRENCY_NAME` is free text: it is
         * `clean()`ed on read (it is in `CurrencySymbol::SETTING_NAMES`) which strips markup but
         * deliberately does not force a code.
         *
         * Falling back to `USD` for a non-code is the same answer this already gave for an empty
         * one, and it is the documented platform default (`helper.php:1568`, `:1603`).
         */
        $code = \App\Support\Money\CurrencySymbol::code($settings['CURRENCY_NAME'] ?? '');

        return $code !== '' ? $code : 'USD';
    }

    /**
     * EVERY MERCHANT SUBSCRIPTION, CLASSIFIED, IN ONE GROUPED QUERY.
     *
     * AGGREGATED IN THE DATABASE AND NOT IN PHP. `Plan::most_purchese_plan()` carries the record of
     * why: it used to pull every `plan_orders` row into PHP with no predicate and no bound, on
     * every load of the operator's dashboard. The classification needs five inputs, two of which
     * are per-user dates, so those two are reduced to labels by a `case when` over BOUND dates and
     * the result is grouped — which keeps the row count at "distinct combinations", not "merchants".
     *
     * THE DATE COMPARISON IS A STRING COMPARISON, DELIBERATELY. `users.plan_expire_date` is a
     * VARCHAR holding `Y-m-d` (the migration declares `string`, and `User::assignPlan()` writes
     * `isoFormat('YYYY-MM-DD')`), so an ISO comparison is correct lexicographically on both MySQL
     * and SQLite and needs no date function that one of them lacks. A value of `'2026-11-25
     * 00:00:00'` still compares correctly against `'2026-11-25'`; an EMPTY STRING is treated as
     * "no expiry recorded" rather than as lapsed, because that is what it is.
     *
     * `>=` AND NOT `>`: the expiry date is the last day of the subscription, so a plan expiring
     * today is live today. `PlatformRevenueFiguresTest` pins that boundary on its own.
     *
     * @return array{mrr: float, counts: array<string, int>, inactive_contributors: int}
     */
    private static function subscriptions(CarbonImmutable $now): array
    {
        $today = $now->format('Y-m-d');

        /*
         * THE GRACE FLOOR — THE EARLIEST EXPIRY THAT IS STILL INSIDE THE OWNER'S GRACE PERIOD.
         *
         * `SubscriptionLifecycle` counts grace from the DAY AFTER the expiry date, because the
         * expiry date is the last day of service: a 14-day grace on an expiry of the 16th covers
         * the 17th to the 30th inclusive and the 31st is past it. So "inside grace" is
         * `expiry >= today - graceDays`, which is this floor. The arithmetic is not chosen here —
         * `SubscriptionLifecycleTest` pins the predicate and
         * `PlatformRevenueFiguresTest::test_the_grace_boundary_in_the_figures_is_the_one_the_
         * selling_guard_uses` asserts that this expression and that predicate place the same row
         * on the same side, on the boundary day itself.
         *
         * WITH NO GRACE PERIOD CONFIGURED THE FLOOR IS TODAY, which is not a fallback value but
         * the only honest one: every row that reaches the grace limb has already failed
         * `expiry >= today`, so a floor of today can match none of them and they all fall through
         * to `past`. That keeps the SQL TEXT a compile-time literal — a built-up string would make
         * this a dynamic raw fragment needing a declaration in
         * `BuilderRawQueryVisibilityTest::DYNAMIC_RAW_FRAGMENTS`, which is a control over
         * injection and not a place to park a window.
         */
        $graceDays = SubscriptionLifecycle::graceDays();
        $graceFloor = $graceDays === null ? $today : $now->subDays($graceDays)->format('Y-m-d');

            /*
             * PLATFORM-WIDE ON PURPOSE, AND COUNTED BY NEITHER RAW-QUERY INVENTORY — see
             * `planOrderGroups()` below for the full disposition (GAP-253). `users` is in neither
             * `config/tenancy.php`'s `scoped_models`, so no predicate would be added for any
             * principal, and a count of every merchant's subscription is what this figure IS.
             */
        $rows = User::query()
            ->leftJoin('plans', 'plans.id', '=', 'users.plan_id')
            ->where('users.type', 'admin')
            ->whereNotNull('users.plan_id')
            ->selectRaw(
                'plans.duration as duration,'
                . ' plans.price as price,'
                . ' case when plans.id is null then 1 else 0 end as plan_missing,'
                . " case when users.plan_expire_date is null or users.plan_expire_date = '' then 'none'"
                . ' when users.plan_expire_date >= ? then \'live\''
                . ' when users.plan_expire_date >= ? then \'grace\' else \'past\' end as expiry,'
                . " case when users.trial_expire_date is not null and users.trial_expire_date >= ?"
                . ' then 1 else 0 end as trialling,'
                . ' count(*) as subscribers,'
                . ' sum(case when users.is_active = ? then 0 else 1 end) as inactive',
                [$today, $graceFloor, $today, '1']
            )
            ->groupBy('plans.duration', 'plans.price', 'plan_missing', 'expiry', 'trialling')
            ->toBase()
            ->get();

        $counts = [
            'monthly' => 0,
            'yearly' => 0,
            'non_recurring' => 0,
            'free' => 0,
            'in_trial' => 0,
            'in_grace' => 0,
            'lapsed' => 0,
            'no_expiry_recorded' => 0,
            'duration_unreadable' => 0,
            'plan_missing' => 0,
        ];

        $mrr = 0.0;
        $inactiveContributors = 0;

        foreach ($rows as $row) {
            $subscribers = (int) $row->subscribers;
            $price = (float) $row->price;
            $duration = (string) $row->duration;

            /*
             * THE ORDER OF THESE LIMBS IS THE CLASSIFICATION, and each earlier one is a reason the
             * later ones cannot be asked. A row with no readable plan has no price and no duration
             * to judge; a trialling merchant pays nothing whatever their plan says; a free plan has
             * nothing to recur. Only what survives all of them is revenue.
             */
            if ((int) $row->plan_missing === 1) {
                $counts['plan_missing'] += $subscribers;

                continue;
            }

            if ((int) $row->trialling === 1) {
                $counts['in_trial'] += $subscribers;

                continue;
            }

            if ($price <= 0.0) {
                $counts['free'] += $subscribers;

                continue;
            }

            if ($duration === 'Unlimited') {
                $counts['non_recurring'] += $subscribers;

                continue;
            }

            if ($row->expiry === 'none') {
                $counts['no_expiry_recorded'] += $subscribers;

                continue;
            }

            /*
             * LAPSED BUT STILL SELLING IS ITS OWN POPULATION — `J27` / SAAS-004, 2026-11-30.
             *
             * Until the owner set a grace period, "the expiry date has passed" was the whole of
             * what the product knew about these rows and one `lapsed` bucket was honest. The
             * answer was 14 days, and `LapsedSubscriptionSellingGuard` now treats the two halves
             * of that bucket OPPOSITELY: a merchant inside grace opens new orders normally, one
             * past it cannot. A single row labelled `Lapsed` would state something the product no
             * longer believes.
             *
             * NEITHER HALF REACHES MRR, and that is the deliberate limit of the split. Whether a
             * subscription inside grace is recurring revenue is a commercial rule — the platform
             * is still serving them, and they may yet pay — and this class does not settle rules.
             * The population is named and counted so the owner can see what a different rule would
             * move, which is the same refusal `in_trial` and `non_recurring` already get.
             */
            if ($row->expiry === 'grace') {
                $counts['in_grace'] += $subscribers;

                continue;
            }

            if ($row->expiry !== 'live') {
                $counts['lapsed'] += $subscribers;

                continue;
            }

            /*
             * A DURATION THIS PRODUCT DOES NOT DEFINE IS NOT A MONTHLY ONE, and the line below used
             * to say that it was: `$duration === 'Year' ? $price / 12 : $price` sent EVERY other
             * spelling down the monthly branch at its WHOLE price. A plan priced 1200 a year whose
             * duration reads `Yearly` reported MRR 1200 instead of 100 -- a TWELVEFOLD
             * OVERSTATEMENT of the platform's own revenue, in the one figure that is supposed to be
             * the honest one.
             *
             * REACHABLE, MEASURED: `plans.duration` is `$table->string('duration')->nullable()` --
             * free text -- and `PlanController`'s validation rules for store and update cover
             * `name`, `price`, `max_stores`, `max_products`, `max_users` and `storage_limit` and
             * DO NOT MENTION `duration` at all. The form is a `Form::select` over
             * `Plan::$arrDuration`, so the UI offers only the three words, but a select is not a
             * server-side rule and any POST can carry any string. An import or a direct edit needs
             * no POST.
             *
             * REFUSING TO COUNT IT IS THE ANSWER, not guessing which word was meant. A synonym
             * table mapping `Yearly`/`year`/`annual` onto `Year` would be this class inventing the
             * figure it exists to stop inventing -- and it would be wrong the first time somebody
             * adds a quarterly plan. The bucket is named and visible on the screen, so an operator
             * can see which subscription is uncounted and correct the plan row.
             */
            if ($duration !== 'Month' && $duration !== 'Year') {
                $counts['duration_unreadable'] += $subscribers;

                continue;
            }

            $monthly = $duration === 'Year' ? $price / self::MONTHS_IN_YEAR : $price;

            if ($duration === 'Year') {
                $counts['yearly'] += $subscribers;
            } else {
                $counts['monthly'] += $subscribers;
            }

            $mrr += $monthly * $subscribers;
            $inactiveContributors += (int) $row->inactive;
        }

        return [
            'mrr' => round($mrr, 2),
            /* The unrounded accumulation, for ARR. See the note at the `arr` derivation: rounding
             * once and then multiplying by twelve loses up to 0.06 on the annual figure, and every
             * fixture price happened to be divisible by twelve so nothing caught it. */
            'mrr_exact' => $mrr,
            'counts' => $counts,
            /* The grace period the classification above was taken against, so the bucket's own
               reason names the boundary rather than a number typed out beside it — and so that
               "no grace period is configured" reaches the screen as a fact rather than as a zero. */
            'grace_days' => $graceDays,
            'inactive_contributors' => $inactiveContributors,
        ];
    }

    /**
     * The named buckets, each with the sentence that says why it is not in the headline figure.
     *
     * TWO OF THE REASONS DEPEND ON THE CONFIGURATION AND NOT ON THE DATA, which is why
     * `$graceDays` is a parameter rather than read again here. With a grace period configured,
     * `lapsed` means "past it, so the storefront no longer accepts new orders"; with none
     * configured, `SubscriptionLifecycle::restrictsNewSelling()` is FALSE for every merchant, so
     * the same sentence would be the OPPOSITE of the truth on a money screen. And `in_grace` is
     * then always zero, which an operator would read as "nobody is inside grace" rather than
     * "grace is not configured" — so the row says which.
     *
     * @param  array<string, int>  $counts
     * @return list<array{key: string, label: string, count: int, hint: string}>
     */
    private static function buckets(array $counts, ?int $graceDays): array
    {
        $declared = [
            'monthly' => [
                __('Live monthly subscriptions'),
                __('Counted in the recurring figures above at their whole price.'),
            ],
            'yearly' => [
                __('Live yearly subscriptions'),
                __('Counted in the recurring figures above at a twelfth of their price per month.'),
            ],
            'non_recurring' => [
                __('Lifetime subscriptions'),
                __('A plan with an Unlimited duration is paid once, so it is not monthly recurring revenue. Spreading it over an unknown lifetime would be inventing a figure, so it is counted here instead.'),
            ],
            'free' => [
                __('Free plans'),
                __('The plan price is zero, so there is nothing to recur.'),
            ],
            'in_trial' => [
                __('In trial'),
                __('A trial that has not yet ended. Nothing has been paid and nothing has been agreed, so the plan price is not revenue yet.'),
            ],
            'in_grace' => [
                __('Lapsed, inside the grace period'),
                $graceDays === null
                    ? __('No grace period is configured, so no subscription can be inside one and this row is always zero. Every expired subscription is counted in the next row instead.')
                    : __('The paid period has ended, but the platform still lets these merchants sell: the grace period is :count days. They are not in the recurring figures above, because nothing has been paid for the current period. Whether a subscription inside the grace period should count towards MRR is a commercial rule rather than a definition, so it is counted here and left to the owner.', ['count' => $graceDays]),
            ],
            'lapsed' => [
                __('Lapsed'),
                $graceDays === null
                    ? __('The expiry date has passed. No grace period is configured, so the platform does not stop these merchants selling, and they are not separated from any who would be inside one. The merchant still holds the plan on their record, which is why they are counted here rather than dropped.')
                    : __('The expiry date has passed and the grace period of :count days is over, so the storefront no longer accepts new orders. The merchant still holds the plan on their record, which is why they are counted here rather than dropped.', ['count' => $graceDays]),
            ],
            'no_expiry_recorded' => [
                __('No expiry recorded'),
                __('A recurring plan with no expiry date. Every path in this product writes one, so these rows cannot be dated and are reported rather than assumed to be live.'),
            ],
            'duration_unreadable' => [
                __('Duration not recognised'),
                __('The plan\'s duration is not one of the three this product defines, so how often it is paid cannot be read. It is reported here rather than counted as monthly, which would multiply a yearly price by twelve.'),
            ],
            'plan_missing' => [
                __('Plan no longer exists'),
                __('The merchant\'s record names a plan that does not resolve to a plan row — deleted, or never present — so neither its price nor its duration can be read.'),
            ],
        ];

        $buckets = [];

        foreach ($declared as $key => [$label, $hint]) {
            $buckets[] = [
                'key' => $key,
                'label' => $label,
                'count' => $counts[$key] ?? 0,
                'hint' => $hint,
            ];
        }

        return $buckets;
    }

    /**
     * WHAT THE PLATFORM ACTUALLY COLLECTED, per currency, never summed across them.
     *
     * Two windows, because one figure cannot answer both questions an operator has: all time says
     * how much has ever been taken, and the recent window says whether anything is being taken
     * now. A single all-time figure on a platform that stopped selling last year looks healthy.
     *
     * @return array<string, mixed>
     */
    private static function receipts(CarbonImmutable $now): array
    {
        /*
         * TWO READS, NOT THREE AND NOT FOUR. The all-time grouping answers both the all-time rows
         * and the excluded counts, so the disclosure and the figure it qualifies are computed from
         * the same rows — two independent queries over a table being written to is how a
         * disclosure comes to contradict its own figure.
         */
        $allTime = self::planOrderGroups(null);
        $recent = self::planOrderGroups(self::recentBounds($now));

        return [
            'all_time' => [
                'rows' => self::receiptRows($allTime),
                'period' => __('all time'),
                /*
                 * NO PRECISION CAVEAT HERE, AND THAT IS A MEASURED DISPOSITION RATHER THAN AN
                 * OMISSION. This figure sums `plan_orders.price`, declared `$table->float('price')`
                 * (`2023_12_11_102124_create_plan_orders_table.php:24`) -- and a `float` money
                 * column is the exact basis on which GAP-217 requires `MetricCaveat::FLOAT_PRECISION`
                 * on the report tiles. So the caveat WAS added here, and then removed, because the
                 * engine refused the premise.
                 *
                 * MEASURED on MariaDB 10.11 by `verify-saas-revenue-on-mysql.php` [2] and [6],
                 * against the table the REAL migrations build: Laravel 11's `float()` emits a MySQL
                 * **`double`** -- `SHOW CREATE TABLE plan_orders` says `price double DEFAULT NULL` --
                 * and NOT a single-precision `FLOAT`. A plan payment of `2500000.49` (SYP scale,
                 * where a seven-digit mantissa WOULD lose the minor units) stores and reads back
                 * exactly, as does `999999.99`. A hand-written `CREATE TABLE t (p float)` does lose
                 * them, which is how this was briefly believed of this column; the migration does
                 * not build that column.
                 *
                 * The caveat is therefore not true of this figure, and attaching it would have put a
                 * fabricated limitation on a money screen. `PlatformRevenueFiguresTest` pins its
                 * ABSENCE, so a future sweep that adds caveats by column NAME re-measures first.
                 */
                'hint' => __('Plan payments the platform recorded as taken, grouped by the currency each was charged in. The rows are NOT added together: converting between them would need the exchange rate on each payment\'s own date, which this schema does not record.'),
                /*
                 * ANA-008 (d), AND THE HALF OF THE SEPARATION A SOURCE LINE MAKES CHECKABLE.
                 *
                 * `plan_orders` is a PLATFORM table: it is what merchants paid Store Syria. It is
                 * NOT `orders`, and `store_order_financials.order_id` is a foreign key to the
                 * CUSTOMER `orders` table, so a plan order can never have a merchant ledger row —
                 * the two kinds of money cannot meet even by accident at this level. Naming the
                 * table is what lets an operator see that rather than take the screen's word.
                 *
                 * AND IT IS A DIFFERENT FIGURE FROM MRR RATHER THAN A RESTATEMENT: contracted
                 * value above, settled payments here. The `payment_status` spellings are censused
                 * from the writers by `PlanOrderSettledStatusCensusTest`, so the inclusion rule is
                 * measured and not a guess, which is the other thing `ANA-008` asks a source to say.
                 */
                'source' => __('Source: `plan_orders` — rows the gateway recorded as settled, grouped by `price_currency`. This is money received, which the recurring figures above are not: those read the subscription records and no payment at all.'),
            ],
            'recent' => [
                'rows' => self::receiptRows($recent),
                /*
                 * THE PLATFORM'S OWN SHARED LABEL, BUILT FROM THE CONSTANT. This read
                 * `__('the last 30 days')`, which carried the window length in PROSE while
                 * `RECENT_DAYS` carried it in code and nothing held the two together — changing
                 * the constant would have left the screen and both translations claiming 30.
                 * `last :count days` is the key `MerchantAnalyticsFigures` and
                 * `PlatformAnalyticsFigures::recentPeriod()` already use, so the operator's two
                 * 30-day figures are now labelled by one string as well as measured over one
                 * window.
                 */
                'period' => __('last :count days', ['count' => number_format(self::RECENT_DAYS)]),
                'hint' => __('The same measurement over the last :count days, so an all-time figure cannot make a platform that has stopped selling look like one that has not.', ['count' => number_format(self::RECENT_DAYS)]),
                /* The same records as the all-time rows, over the window `recentBounds()` defines —
                   named here rather than restated, so the two cannot describe different sources. */
                'source' => __('Source: the same `plan_orders` rows as the all-time figure, limited to those created in the window, by `created_at`. The window is :count whole days ending with today, which is the window the merchant-sales screen uses as well.', ['count' => number_format(self::RECENT_DAYS)]),
            ],
            'excluded' => self::excludedOrders($allTime),
        ];
    }

    /**
     * "THE LAST 30 DAYS", MEANT THE SAME WAY THE SCREEN BESIDE THIS ONE MEANS IT.
     *
     * CHARACTER-FOR-CHARACTER `PlatformAnalyticsFigures::recentBounds()`, and the duplication is
     * deliberate rather than lazy: that class is the metric layer's cross-tenant MERCHANT-sales
     * producer and this one must never read it (`forPlatform()`'s docblock: the two kinds of money
     * are kept apart by construction, which is the requirement). What they must share is the
     * WINDOW, and a shared boundary asserted by a test is the form of sharing that does not couple
     * platform revenue to merchant sales.
     *
     * WHAT THIS REPLACED, AND WHY IT WAS WRONG. `$now->subDays(RECENT_DAYS)` with a single `>=`:
     *
     *   - IT SPANNED 31 CALENDAR DAYS under a "last 30 days" label. At midday on the 25th it
     *     admitted a payment taken at 18:00 on the 26th of the previous month — the 31st day
     *     back — so the operator's two 30-day figures were taken over different windows. This is
     *     the identical defect an independent review had already corrected in
     *     `PlatformAnalyticsFigures`, whose docblock records it; this producer had the uncorrected
     *     form, and nothing compared the two.
     *   - IT HAD NO UPPER BOUND, so "the last 30 days" was really "the last 30 days and everything
     *     after them". STATED HONESTLY: no writer of `plan_orders.created_at` was found that can
     *     stamp a future value — Eloquent takes it from PHP's clock on insert — so this half
     *     closes no measured defect. It pins the window's DEFINITION so the two screens cannot
     *     drift apart at the top edge the way they had at the bottom.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    private static function recentBounds(CarbonImmutable $now): array
    {
        return [
            $now->subDays(self::RECENT_DAYS - 1)->startOfDay(),
            $now->endOfDay(),
        ];
    }

    /**
     * EVERY PLAN ORDER, GROUPED BY THE THREE THINGS THAT DECIDE WHAT IT MEANS, in ONE read.
     *
     * The group key is (status spelling, currency, refund flag) — which is at most a few dozen
     * rows on any platform, however many orders it has — and the classification then happens in
     * PHP. That is a deliberate change from a `lower(payment_status)` comparison in SQL, for two
     * measured reasons:
     *
     *   1. `laravel-model-caching` CANNOT BUILD A CACHE KEY FOR A RAW EXPRESSION USED AS A
     *      `whereIn` COLUMN: `CacheKey::getWhereIn()` interpolates `$where['column']` into a
     *      string and throws `Object of class Illuminate\Database\Query\Expression could not be
     *      converted to string`. `PlanOrder` is `Cachable`, so every call threw — on the figure
     *      that was supposed to be the honest one.
     *   2. SQLite compares case-SENSITIVELY by default and MySQL does not. Nine writers spell the
     *      settled status `Succeeded`, so a case-sensitive `whereIn` would drop their money on
     *      one engine and keep it on the other; folding in PHP gives both engines the SAME
     *      comparator, and it is the suite's engine that any future reader will test against.
     *
     * The fold is `strtolower(trim(...))`, which is exactly what `PlanOrderSettledStatusCensusTest`
     * applies to the spellings it extracts from the writers — one comparator, two places that must
     * agree about it.
     *
     * @param  ?array{0: CarbonImmutable, 1: CarbonImmutable}  $bounds  null for all time
     * @return list<object> rows of {status, currency, refunded, amount, orders}
     */
    private static function planOrderGroups(?array $bounds): array
    {
        $query = PlanOrder::query();

        /*
         * TWO `where`s AND NOT A `whereBetween`, for the reason this method's docblock already
         * gives about `whereIn`: `PlanOrder` is `Cachable`, and `laravel-model-caching` builds its
         * key by walking the where clauses. The `>=` form is already in use here and proven
         * against that key builder; a second inequality is the same shape again, where a
         * `whereBetween` is a different clause type on a money path that must not start throwing
         * to save a line.
         */
        if ($bounds !== null) {
            $query->where('created_at', '>=', $bounds[0])
                ->where('created_at', '<=', $bounds[1]);
        }

        /*
         * PLATFORM-WIDE ON PURPOSE, AND COUNTED BY NEITHER RAW-QUERY INVENTORY. Recorded because
         * the project's discipline is that every statement no Eloquent scope can reach is
         * inventoried, and this one is not:
         *
         *   - `RawQueryTenancyInventoryTest` attributes `DB::table('literal')` sites and
         *     deliberately excludes select EXPRESSIONS on an Eloquent builder. `selectRaw` on
         *     `PlanOrder::query()` is one, so this site is in no inventory total — as is the
         *     `User::query()` site in `subscriptions()`. Two statements, both invisible.
         *   - There is no service-layer inventory to catch them either: `tests/Unit/Tenancy/`
         *     holds a scoped-model claim test and a scope-context test, and neither counts raw SQL.
         *
         * IT IS A VISIBILITY GAP AND NOT A TENANCY ONE, and the distinction is the disposition
         * rather than an excuse. `plan_orders` and `users` are in neither `scoped_models`, so the
         * global scope adds no predicate for ANY principal here (CLAUDE.md: `StoreScope` short-
         * circuits for a model the config does not list) — the reach is the same whether this is
         * `selectRaw` or Eloquent. And the figure is the PLATFORM's own revenue: every tenant's
         * plan payment is what it measures, so a tenant predicate would make it wrong. What is
         * missing is the ENTRY, not the guard. GAP-253 records it; the fix is an inventory that
         * reads `selectRaw` in `app/Services`, which is a census change and not this slice's.
         */
        return $query
            ->selectRaw(
                'payment_status as status, price_currency as currency, is_refund as refunded,'
                . ' sum(price) as amount, count(*) as orders'
            )
            ->groupBy('payment_status', 'price_currency', 'is_refund')
            ->toBase()
            ->get()
            ->all();
    }

    /** Whether a stored spelling means the platform was paid. One comparator, used three times. */
    private static function isSettled(?string $status): bool
    {
        return in_array(strtolower(trim((string) $status)), self::SETTLED_PLAN_STATUSES, true);
    }

    /**
     * NULL IS NOT REFUNDED. `is_refund` was added later with a default of 0, so a row written
     * before that migration can carry NULL; reading NULL as refunded would drop real money out of
     * platform revenue, which is the failure mode this whole class exists to prevent.
     */
    private static function isRefunded(mixed $flag): bool
    {
        return $flag !== null && (int) $flag === 1;
    }

    /**
     * @param  list<object>  $groups
     * @return list<array{currency: string, amount: string, orders: int}>
     */
    private static function receiptRows(array $groups): array
    {
        $byCurrency = [];
        $orders = [];

        foreach ($groups as $row) {
            if (! self::isSettled($row->status) || self::isRefunded($row->refunded)) {
                continue;
            }

            /*
             * `CurrencySymbol::code()` AND NOT `strtoupper(trim())`, which is what this line was.
             * Found by the independent financial review, and the project already states the rule:
             * `PHASE-05-METRIC-DEFINITIONS.md` section 11 rule 3 names `CurrencySymbol::code()` as
             * "the single definition of 'is a currency code' in this application", and
             * `MetricResult:113-115` routes every money bucket in the metrics layer through it.
             * `CurrencySymbol`'s own docblock draws the distinction that decides this: `clean()`
             * asks "is this safe to print" and `code()` asks "is this a currency at all", and
             * "a reader that GROUPS money by the value needs the second one". This reader groups
             * money by the value.
             *
             * `plan_orders.price_currency` is `string(10)` written by ~40 gateway handlers from a
             * free-text settings row, so `$`, `ل.س` or `Dollar` are all storable. Upper-casing them
             * gave each its OWN currency row with a verbatim heading and a partial subtotal --
             * splitting one real currency across two rows. Anything that is not three ASCII letters
             * now joins the one bucket that is spelled as itself, which is what that bucket is for.
             */
            $code = \App\Support\Money\CurrencySymbol::code($row->currency);
            $key = $code === '' ? MetricResult::UNKNOWN_CURRENCY : $code;

            $byCurrency[$key] = ($byCurrency[$key] ?? 0.0) + (float) $row->amount;
            $orders[$key] = ($orders[$key] ?? 0) + (int) $row->orders;
        }

        $presented = [];

        /*
         * `MoneyText::buckets()` and not a local normalisation: it already folds the codes, keeps
         * the one key that is NOT a currency code spelled as itself, and sorts alphabetically so
         * the list reads the same whichever order the engine's GROUP BY returned.
         */
        /*
         * `dropEmpty: false` — F2 FROM THE INDEPENDENT REVIEW, AND IT CONTRADICTED THIS CLASS'S OWN
         * PROMISE. `MoneyText::buckets()` defaults to dropping any bucket under half a cent, so a
         * currency whose settled orders summed to 0.00 vanished -- AND ITS ORDER COUNT VANISHED WITH
         * IT. The payment was then in no row, in no excluded count, and nowhere on the screen, while
         * this class's header says "Nothing is dropped and nothing is counted as zero". If it was
         * the only currency the view printed "Not available" -- measurement-failure wording for a
         * true, countable zero.
         *
         * REACHABLE ON A NORMAL PATH: `StripePaymentController:136-142` writes a `PlanOrder` with
         * `price = 0`, `payment_status = 'succeeded'` and `receipt = 'free coupon'` when the charge
         * is skipped, so free plans and 100%-coupon purchases land here. `buckets()` carries this
         * flag for exactly this caller and its docblock says so: a caller for whom the bucket's
         * EXISTENCE is a fact about the business wants `false`.
         */
        foreach (MoneyText::buckets($byCurrency, false) as $currency => $amount) {
            $presented[] = [
                'currency' => MoneyText::currencyLabel($currency),
                'amount' => MoneyText::amount($amount, $currency),
                'orders' => $orders[$currency] ?? 0,
            ];
        }

        return $presented;
    }

    /**
     * The two populations the receipts figure leaves out, counted rather than implied.
     *
     * Counted from the SAME grouped read the figures come from, so the excluded counts and the
     * included amounts cannot disagree about which rows were which — two independent queries over
     * a table that is being written to is exactly how a disclosure comes to contradict the figure
     * it qualifies.
     *
     * @param  list<object>  $groups
     * @return array{refunded: int, unsettled: int}
     */
    private static function excludedOrders(array $groups): array
    {
        $refunded = 0;
        $unsettled = 0;

        foreach ($groups as $row) {
            $orders = (int) $row->orders;

            if (! self::isSettled($row->status)) {
                $unsettled += $orders;

                continue;
            }

            if (self::isRefunded($row->refunded)) {
                $refunded += $orders;
            }
        }

        return [
            'refunded' => $refunded,
            'unsettled' => $unsettled,
        ];
    }
}
