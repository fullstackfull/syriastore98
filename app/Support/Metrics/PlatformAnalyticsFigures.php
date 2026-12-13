<?php

namespace App\Support\Metrics;

use App\Models\Store;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Shetabit\Visitor\Models\Visit;

/**
 * P5-7 — THE PLATFORM OPERATOR'S CROSS-TENANT FIGURES.
 * =================================================================================================
 *
 * The same metrics as `/analytics`, summed across every tenant, for the one principal entitled to
 * see them. It reuses `App\Support\Metrics` rather than writing its own SQL, so the platform view
 * and a merchant's own view cannot disagree about one number — which is the defect this reuse
 * exists to prevent, and the same reason `/analytics` and `/finance` share FinanceLedgerFigures.
 *
 * THIS CLASS IS NOT AN AUTHORIZATION BOUNDARY AND MUST NEVER BE THE ONLY ONE. It deliberately
 * reads EVERY store, so calling it from a merchant-reachable handler would be a cross-tenant
 * disclosure. `Store` is `Cachable` and is NOT in `config/tenancy.php`'s `scoped_models`, so no
 * global scope narrows the read for anybody: that is what makes the figures possible here and what
 * makes each caller's own gate load-bearing.
 *
 * IT HAS TWO CALLERS, AND THEY ARE GATED DIFFERENTLY. This sentence used to name one gate and was
 * left false when the second caller arrived:
 *
 *   - `forPlatform()` -- `PlatformAnalyticsController`, behind `PlatformOperatorOnly` ON THE ROUTE,
 *     which answers 403 (never 401 — the shipped Flutter app forces a logout on any 401).
 *   - `topStoresByOrderValue()` and `topStoresByPageViews()` -- `HomeController::
 *     handleSuperAdmin()`, which carries NO route middleware of its own. Its gate is the dispatch in `HomeController::index()`: a
 *     `UserPolicy::isOperator($user)` call -- the SAME definition `PlatformOperatorOnly` uses.
 *     `OperatorDashboardTopStoresTest` holds a merchant out of it, and a mutation that dispatches
 *     every signed-in user there is caught. THIS CLAUSE WENT STALE A SECOND TIME, in the direction
 *     that produces a MISSED finding: it named an exact `$user->type == 'super admin'` and called
 *     it STRICTER than `isOperator()`. That comparison is gone -- `ADM-001`/`GAP-231` replaced it
 *     with `isOperator()` precisely BECAUSE the two disagreed for `'super admin '` -- and the
 *     surviving helper lowercases and rtrims, so it ADMITS `'Super Admin'` and a trailing space,
 *     which `==` refused. Both are operator-only in substance and the looser one is the correct
 *     one; what was wrong was a paragraph whose whole job is to say which caller is gated by what.
 *     Found by an independent authorization review, not by a test: nothing reads a docblock.
 *
 * A third caller must bring a third gate. Nothing in this class will refuse it.
 *
 * THREE THINGS ARE HARDER ACROSS TENANTS THAN WITHIN ONE, and each is answered by refusing to
 * invent rather than by producing a number:
 *
 * 1. CURRENCY. `store_order_financials.currency_code` differs between stores, so a cross-tenant
 *    money figure is a SET of per-currency amounts, not a total. `MetricResult::total()` throws on
 *    more than one bucket, by design. Summing them would need historical FX rates at each order's
 *    own date, and no such record exists in this schema — `currency_rates` holds current rates and
 *    nothing stamps a rate onto an order. So payments are reported PER CURRENCY and never summed,
 *    and the screen says why. A single platform revenue number is the figure an operator most
 *    wants and the one this data cannot support honestly.
 *
 * 2. COVERAGE IS PER STORE, so a SUM over stores is only fully vouched for from the date the LAST
 *    contributing store became covered — the intersection, which is the latest `verifiedFrom()`
 *    among the included stores, not the earliest and not the platform's own oldest order. Using
 *    the earliest would claim coverage the ledger does not have for the other stores.
 *
 * 3. A STORE THE LEDGER CANNOT VOUCH FOR AT ALL is excluded from the money figures and COUNTED,
 *    never silently dropped and never counted as zero. A zero would read as "that tenant sold
 *    nothing"; the truth is "we cannot say".
 *
 * Counts of rows — stores, orders, buyers — need neither a currency nor the ledger, so they are
 * always available and are not subject to any of the above. **That sentence is load-bearing and was
 * briefly false:** the first version computed `buyers` on `CustomerRetention`'s DEFAULT basis, which
 * is settled-only and therefore reads the ledger. See `buyers()` for why it now passes `false`.
 */
final class PlatformAnalyticsFigures
{
    /** The merchant screen's own recent window, so the two surfaces mean the same thing by "recent". */
    private const RECENT_DAYS = 30;

    /**
     * @return array<string, mixed> tiles for resources/views/platform/analytics.blade.php
     *
     * GAP-152 / P05-04: `stores`, `orders`, `visits`, `buyers` and `retention` are each a
     * `CaveatedFigure`, whose words are derived from its caveat list, and so is `conversion`.
     * `payments`, `profit`, `redemptions`, `devices`, `channels`, `deviceChannels`, `sources`,
     * `campaigns` and `loyalty` are NOT single figures -- they are `rows` blocks, and the carrier
     * holds one value -- so they keep the three-key array shape `FigureCsv::currencyRows()` and
     * `breakdownRows()` read. That remainder is deliberate and is named rather than left to be
     * rediscovered.
     *
     * `redemptions` IS A ROWS BLOCK HERE AND A TILE ON THE MERCHANT SCREEN, which is the one pair
     * whose SHAPES differ. The reason is decision 1 below and not a presentation choice: a
     * cross-tenant money figure is a set of per-currency amounts and never a total, exactly as
     * `payments` and `profit` already are. `MerchantAndPlatformFigureParityTest` pairs the figure
     * GROUPS and not their shapes, for this reason.
     */
    public static function forPlatform(?CarbonInterface $now = null): array
    {
        $now = $now ? CarbonImmutable::parse($now) : CarbonImmutable::now();

        $storeIds = Store::query()->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all();

        $coverage = self::coverageAcrossStores($storeIds, $now);

        /*
         * READ ONCE FOR THE WHOLE SCREEN -- see `visitAttribution()`. The Page views tile, the two
         * visitor-authored breakdowns and the conversion rate all stand on these three numbers,
         * and reading them per figure is how a remainder row comes to disagree with the tile above
         * it.
         */
        $attribution = self::visitAttribution($storeIds, $now);

        return [
            'stores' => self::stores($storeIds, $coverage),
            'orders' => self::orders($storeIds, $now),
            'visits' => self::visits($storeIds, $now, $attribution),
            'conversion' => self::conversion($storeIds, $now, $attribution),
            'buyers' => self::buyers($storeIds, $now),
            'retention' => self::retention($coverage),
            'payments' => self::payments($coverage),
            'profit' => self::profit($coverage),
            'redemptions' => self::redemptions($storeIds, $now),

            /*
             * `D-N35` / `P05-14` -- THE FIVE COUNTERPARTS OF THE FIGURES THAT REACHED NO SURFACE.
             *
             * `MerchantAnalyticsFigures` gained the five §1–§10 metrics nothing rendered, and
             * `MerchantAndPlatformFigureParityTest` is explicit that a merchant figure group is
             * *"either delivered across tenants or declared blocked with what blocks it"*. None of
             * the five is blocked by anything: every one reads a table that carries `store_id`
             * either directly or through its order, and `MetricScope::stores()` has taken a list
             * since the layer was built. So they are built rather than declared.
             *
             * TWO SHAPES, AND THE SPLIT IS THE METRICS' OWN. §4, §5 and §6 are one amount each, so
             * they are per-currency blocks like `payments` and `profit`. §3 and §10 are several
             * amounts each -- three reasons, two charges -- and collapsing them is what their own
             * definitions forbid, so they are breakdowns whose rows carry the part AND the
             * currency.
             */
            /*
             * `P05-10` / `P5-5` -- THE OPERATOR'S HALF OF COUPON AND PROMOTION ANALYTICS, built in
             * the same change as the merchant's for the reason `P05-14`'s Gap records FOUR times:
             * a figure added on one screen and not the other leaves the operator reading a
             * different book from their merchants. `MerchantAndPlatformFigureParityTest` declares
             * the pair.
             */
            'couponPerformance' => self::couponPerformanceAcrossStores($storeIds, $now),
            'unpaidOrders' => self::unpaidOrdersAcrossStores($coverage),
            'cancellations' => self::cancellationsAcrossStores($coverage),
            'refundsPaid' => self::refundsPaidAcrossStores($storeIds, $now),
            'netReceipts' => self::netReceiptsAcrossStores($storeIds, $now),
            'shippingAndTax' => self::shippingAndTaxAcrossStores($coverage),
            'devices' => self::devices($storeIds, $now),
            'channels' => self::channels($storeIds, $now, $attribution['visits']),
            'deviceChannels' => self::deviceChannels($storeIds, $now, $attribution['visits']),
            'sources' => self::sources($storeIds, $now),
            'campaigns' => self::campaigns($storeIds, $now),
            'loyalty' => self::loyalty($storeIds, $now),
            'coverage' => $coverage,
        ];
    }

    /**
     * THE INTERSECTION, which is the whole of decision 2 above.
     *
     * `included` are the stores whose ledger can vouch for some period. `verifiedFrom` is the
     * LATEST start among them, because a sum is only as covered as its least-covered contributor;
     * a store covered for all time contributes no constraint and so contributes no date.
     *
     * @param  list<int>  $storeIds
     * @return array{included: list<int>, excluded: list<int>, verifiedFrom: ?CarbonImmutable, allComplete: bool, undatedWithoutRow: int}
     */
    private static function coverageAcrossStores(array $storeIds, CarbonImmutable $now): array
    {
        $included = [];
        $excluded = [];
        $verifiedFrom = null;
        $allComplete = true;
        $undatedWithoutRow = 0;

        foreach ($storeIds as $storeId) {
            $store = LedgerCoverage::forStore($storeId, $now);

            if ($store->window() === null) {
                $excluded[] = $storeId;

                continue;
            }

            $included[] = $storeId;
            $undatedWithoutRow += $store->undatedOrdersWithoutRow();

            if (! $store->isComplete()) {
                $allComplete = false;
            }

            $from = $store->verifiedFrom();

            if ($from !== null && ($verifiedFrom === null || $from->greaterThan($verifiedFrom))) {
                $verifiedFrom = $from;
            }
        }

        return [
            'included' => $included,
            'excluded' => $excluded,
            'verifiedFrom' => $verifiedFrom,
            'allComplete' => $allComplete,
            'undatedWithoutRow' => $undatedWithoutRow,
        ];
    }

    /** @param array{included: list<int>, excluded: list<int>, verifiedFrom: ?CarbonImmutable, allComplete: bool, undatedWithoutRow: int} $coverage */
    private static function stores(array $storeIds, array $coverage): CaveatedFigure
    {
        $excluded = count($coverage['excluded']);

        /* A COUNT OF STORES, so no caveat in the vocabulary describes a known limit of it: every
           one of the twelve keys qualifies a money or a records-based figure. What this tile has to
           say is which stores the money figures below it leave out, and that is its meaning. */
        return CaveatedFigure::of(
            self::ltr(number_format(count($storeIds))),
            __('now'),
            [],
            [
                $excluded === 0
                    ? __('Every store on the platform. All of them have a financial record that can be read.')
                    : __('Every store on the platform. :count of them have no financial record this view can read, so they are left out of the money figures below rather than counted as zero.', [
                        'count' => self::ltr(number_format($excluded)),
                    ]),
            ],
        );
    }

    /** How many stores each currency's list shows -- the panel has always been a top five. */
    private const TOP_STORES = 5;

    /** The fallback `ReportController::financeReport()` applies to a store with no currency setting. */
    private const FALLBACK_CURRENCY = 'USD';

    /**
     * P05-14 / P05-19 (GAP-162, GAP-167) -- THE OPERATOR DASHBOARD'S TOP STORES, BY ORDER VALUE.
     *
     * ONE RANKED LIST PER CURRENCY, NEVER ONE LIST. Point 1 of this class's docblock is the rule:
     * a cross-tenant money figure is a SET of per-currency amounts, because nothing stamps an
     * exchange rate onto an order. A ranking is a comparison, and comparing two currencies by
     * their digits is the same error as adding them. The panel this replaces did exactly that --
     * `SUM(final_price) ... ORDER BY total_amount DESC` across every store -- so a store trading in
     * a large-nominal currency outranked every dollar store by arithmetic alone.
     *
     * WITHIN one currency nothing changes: order value, highest first, top five. On a platform
     * whose stores all trade in one currency this is the list the dashboard always showed, now
     * printed in that currency instead of the signed-in operator's own store's.
     *
     * THE SCOPE IS A REQUIRED ARGUMENT, so the breadth of the read is written at the call site
     * (P05-19) rather than implied by which method was called. This class is still not an
     * authorization boundary -- see the docblock above -- and the caller is still responsible for
     * being reachable by the operator alone.
     *
     * THE BASIS EXCLUDES CANCELLED ORDERS AS OF 2026-12-06, AND THAT IS `D-N31` ANSWERED.
     *
     * It summed every order placed, cancelled ones included, and said so on the panel. `D-N31`
     * asked whether it should follow owner decision F257, which excludes cancellations from the
     * MERCHANT dashboard's order value and names that figure and not this one. The register's own
     * engineering note recommended (a) -- follow F257 -- while refusing to implement it, because
     * extending a decision to a figure it does not name is how a rule gets invented.
     *
     * **DECIDED (a), under this session's authority to settle a business-rule default rather than
     * leave an approved requirement waiting.** The panel is titled *Top Selling Store*: a cancelled
     * order is not a sale, and one figure name carrying two meanings on two dashboards is the
     * defect this whole metric layer exists to prevent -- the same argument that made this panel go
     * through `GrossMerchandiseValue` instead of its own SQL. (b) would have kept a ranking of
     * ACTIVITY under a title that says sales; (c), ranking on payments collected, was refused for
     * the reason the register gives: it is only as complete as each store's financial record, so
     * some stores could not be ranked at all and a RANKING with missing entrants is worse than one
     * on a stated basis.
     *
     * ONE ARGUMENT, NOT A SECOND QUERY: `new GrossMerchandiseValue(false)`. The exclusion is the
     * metric's own flag, it travels in `notes()['cancellations']`, and §11's rule is satisfied
     * because the panel states which basis it used -- now in the other direction.
     *
     * `orders()` BELOW IS DELIBERATELY NOT CHANGED. It is a COUNT of orders placed, and its
     * merchant twin counts orders placed too (`ReportFigureNote::ordersPlaced()`), so the two
     * screens already agree. `D-N31` is about what the word *value* means in a ranking, and
     * changing a count of orders to match would make the operator's Orders tile disagree with
     * every merchant's.
     *
     * AN ORDER WITH NO RECORDED CURRENCY takes its STORE's own currency setting. That is the same
     * assumption `MetricResult::assumingUnknownCurrencyIs()` makes for a merchant's tiles, applied
     * per store because here every row is a different store.
     *
     * @return array<string, list<array{store_id: int, name: string, orders: int, amount: float, value: string}>>
     *         currency code => that currency's stores, highest order value first
     */
    public static function topStoresByOrderValue(MetricScope $scope): array
    {
        // `false` = cancellations EXCLUDED -- `D-N31`, decided 2026-12-06; see the docblock.
        $metric = new GrossMerchandiseValue(false);
        $window = MetricWindow::allTime();

        /*
         * STEP 1 -- THE DISTINCT RECORDED SPELLINGS. One row per spelling, not per store.
         *
         * THIS METHOD USED TO READ EVERY (store, currency) PAIR ON THE PLATFORM INTO PHP and rank
         * there, because the bucket key is not the column -- see the fallback below. Its caller's
         * scope is every store there is, so that read, the `Store` name read and the `Setting`
         * read each grew with the number of tenants, on the operator's landing page. The panel
         * this replaced ranked and limited in SQL and returned five rows; the bound was lost when
         * the ranking moved into PHP, and this is it restored. The answer is unchanged: every one
         * of `OperatorDashboardTopStoresTest`'s cases, the fallback and duplicate-setting ones
         * included, passes against both shapes.
         */
        $recorded = $metric->distinctCurrencies($scope, $window);

        if ($recorded === []) {
            return [];
        }

        /*
         * STEP 2 -- WHICH SPELLINGS SHARE A CURRENCY, AND WHICH NAME NO CURRENCY AT ALL.
         *
         * THROUGH `CurrencySymbol::code()`, exactly as before and for the same reasons. A currency
         * code is merchant-written -- a store setting, snapshotted onto each order -- so it is
         * neither trusted to be safe to print nor trusted to be a currency. `code()` answers both:
         * three ASCII letters, case folded, or ''.
         *
         * `clean()` ALONE WAS NOT ENOUGH, and that was the correction. It removes markup and
         * control characters, which a SYMBOL passes intact, so `$` and `ل.س` were taken for
         * currencies -- and P5-R14 measured that the two storefront-API order writers really did
         * stamp the symbol into `orders.currency_code`, with owner decision D-N34 leaving those
         * rows in place. A store whose orders came through both writers was therefore listed once
         * per spelling, each with a partial subtotal, under a heading reading `$`.
         *
         * NORMALISATION STAYS IN PHP. Pushing it into SQL -- so one grouped query could do the
         * whole job -- would put this rule in a second language, in two dialects, with SQLite's
         * string functions standing in for MySQL's in every test. That is the defect class this
         * codebase keeps paying for, so the SQL groups by the raw column and PHP decides what the
         * raw values mean.
         */
        /** @var array<string, list<?string>> $spellingsByCurrency */
        $spellingsByCurrency = [];
        /** @var list<?string> $uncodedSpellings */
        $uncodedSpellings = [];

        foreach ($recorded as $spelling) {
            $code = \App\Support\Money\CurrencySymbol::code($spelling ?? '');

            if ($code === '') {
                $uncodedSpellings[] = $spelling;

                continue;
            }

            $spellingsByCurrency[$code][] = $spelling;
        }

        /*
         * STEP 3 -- THE STORES WHOSE BUCKET THE DATABASE CANNOT KNOW, computed exactly.
         *
         * An order with no recorded currency, or one carrying a symbol, takes its STORE's own
         * currency setting, and only then the product-wide default. That is the same assumption
         * `MetricResult::assumingUnknownCurrencyIs()` makes for a merchant's tiles, applied per
         * store because here every row is a different store -- and it is why a ranked SQL query
         * per currency cannot do the whole job: the bucket for these rows is in another table.
         *
         * So they are read separately and in full, and they are the only rows that still cost one
         * read per store. That set is the legacy one D-N34 left in place: it does not grow with
         * the platform, and on a platform without it steps 3 and 6 do not run at all.
         */
        $exact = $uncodedSpellings === []
            ? []
            : self::figuresForStoresNeedingTheirOwnSetting($metric, $scope, $window, $uncodedSpellings);

        /*
         * STEP 4 -- ONE RANKED, LIMITED QUERY PER CURRENCY.
         *
         * Each returns at most `TOP_STORES` rows, summed over every spelling of that currency, so
         * a store appears once and the engine does the ranking it has the index for.
         *
         * WHY FIVE IS ENOUGH TO BE EXACT: a store with no uncoded rows has its whole total in this
         * query, so if five stores outrank it here, each of those five has a total at least as
         * large and it is genuinely not in the top five. A store WITH uncoded rows is in `$exact`
         * by construction, whether or not this query kept it.
         */
        /** @var array<string, array<int, array{amount: float, orders: int}>> $candidates */
        $candidates = [];

        foreach ($spellingsByCurrency as $code => $spellings) {
            foreach ($metric->topStoresForCurrencies($scope, $window, $spellings, self::TOP_STORES) as $row) {
                $candidates[$code][$row['store_id']] = [
                    'amount' => $row['amount'],
                    'orders' => $row['orders'],
                ];
            }
        }

        /*
         * STEP 5 -- the exact figures REPLACE whatever step 4 credited those stores with, because
         * step 4 counted only their coded rows. A store's figure can only rise this way, so it
         * cannot promote anyone else into the top five, and a store demoted out of it is still a
         * candidate and is simply ranked below the five that remain.
         */
        foreach ($exact as $code => $stores) {
            foreach ($stores as $storeId => $figure) {
                $candidates[$code][$storeId] = $figure;
            }
        }

        if ($candidates === []) {
            return [];
        }

        /*
         * STEP 6 -- NAMES, FOR THE CANDIDATES ALONE. This was one query over every store with an
         * order; it is now one query over at most five stores per currency plus the legacy set.
         */
        $wanted = [];

        foreach ($candidates as $stores) {
            foreach (array_keys($stores) as $storeId) {
                $wanted[$storeId] = (int) $storeId;
            }
        }

        $names = Store::query()->whereIn('id', array_values($wanted))->pluck('name', 'id');

        // Alphabetical, so the panel reads the same whichever order the engine grouped in.
        ksort($candidates);

        $ranked = [];

        foreach ($candidates as $currency => $stores) {
            // Highest order value first; the store id breaks a tie so two stores on the same
            // amount do not swap places between requests. The same rule the SQL ordered by.
            uksort($stores, static fn (int $a, int $b): int => [$stores[$b]['amount'], $a] <=> [$stores[$a]['amount'], $b]);

            foreach ($stores as $storeId => $figure) {
                // A store deleted between the ranking and this read has nothing to be listed
                // under, and loses its place rather than shifting the list -- which is what
                // `topStoresByPageViews()` has always done with a view logged against a store that
                // no longer exists.
                if (! isset($names[$storeId])) {
                    continue;
                }

                if (count($ranked[$currency] ?? []) >= self::TOP_STORES) {
                    break;
                }

                $ranked[$currency][] = [
                    'store_id' => (int) $storeId,
                    'name' => (string) $names[$storeId],
                    'orders' => (int) $figure['orders'],
                    'amount' => (float) $figure['amount'],
                    'value' => MoneyText::amount((float) $figure['amount'], (string) $currency),
                ];
            }
        }

        return $ranked;
    }

    /**
     * THE LEGACY ROWS' STORES, AND THEIR WHOLE FIGURE -- the one part of this panel that still
     * costs a read per store, bounded by a set that does not grow.
     *
     * TWO READS OF THE ORDERS, AND THE SECOND IS THE WIDER ONE ON PURPOSE. The first finds WHO has
     * an uncoded row. The second reads ALL of those stores' rows, coded ones included, because a
     * store's total in one currency can come from both: its setting may normalise to the same code
     * its coded rows carry, and adding only half of it would understate the store on the very
     * screen that ranks it.
     *
     * @param  list<?string>  $uncodedSpellings  recorded spellings that are not currency codes
     * @return array<string, array<int, array{amount: float, orders: int}>> currency => store => figure
     */
    private static function figuresForStoresNeedingTheirOwnSetting(
        GrossMerchandiseValue $metric,
        MetricScope $scope,
        MetricWindow $window,
        array $uncodedSpellings,
    ): array {
        $uncoded = $metric->perStore($scope, $window, null, $uncodedSpellings);

        $storeIds = array_values(array_unique(array_map(
            static fn (array $row): int => (int) $row['store_id'],
            $uncoded
        )));

        if ($storeIds === []) {
            return [];
        }

        /*
         * NEWEST ROW FIRST, so that `pluck()` -- which keeps the LAST value it sees for a key --
         * ends on each store's OLDEST row. That is the row `ReportController::financeReport()`'s
         * `->value('value')` reads for the same setting, so a store with duplicate rows is given
         * the same currency on both screens instead of whichever the engine returned last.
         */
        $configured = \App\Models\Setting::query()
            ->whereIn('store_id', $storeIds)
            ->where('name', 'defult_currancy')
            ->orderByDesc('id')
            ->pluck('value', 'store_id');

        /** @var array<string, array<int, array{amount: float, orders: int}>> $exact */
        $exact = [];

        foreach ($metric->perStore($scope, $window, $storeIds) as $row) {
            $storeId = (int) $row['store_id'];

            $code = \App\Support\Money\CurrencySymbol::code($row['currency'] ?? '');

            if ($code === '') {
                $own = \App\Support\Money\CurrencySymbol::code($configured[$storeId] ?? '');
                $code = $own !== '' ? $own : self::FALLBACK_CURRENCY;
            }

            // Summed, because 'usd' and 'USD' -- or a recorded code and the store's own -- are one
            // currency once normalised, and a store must appear once in its currency's list.
            $exact[$code][$storeId]['amount'] = round(($exact[$code][$storeId]['amount'] ?? 0.0) + $row['amount'], 2);
            $exact[$code][$storeId]['orders'] = ($exact[$code][$storeId]['orders'] ?? 0) + $row['orders'];
        }

        return $exact;
    }

    /**
     * P05-19 (GAP-167) -- THE OPERATOR DASHBOARD'S MOST-VIEWED STORES.
     *
     * COUNTED BY THE DATABASE, FIVE ROWS BACK. What this replaces pulled the `store_id` of EVERY
     * row in the visit log into a PHP array and counted it there, on every load of the operator's
     * landing page. That table gains a row for every themed storefront request of every tenant,
     * crawlers included, and nothing prunes it -- so the page's memory use grew with the whole
     * platform's traffic. `store_id` is indexed (`AnalyticsPeriod` records that as verified
     * against the schema), and a grouped count over it is the read that index serves.
     *
     * THE SCOPE IS A REQUIRED ARGUMENT, as it is for the money ranking above. The visit log is
     * not in `config/tenancy.php`'s `scoped_models`, so no global scope narrows it for anybody;
     * the old read was cross-tenant by the absence of a predicate. Naming the stores also settles
     * what the old one got wrong at the edges: a page view logged against a store that no longer
     * exists is not a store, and took one of the five places before the view skipped it.
     *
     * WHAT THE NUMBER IS: page views, every one recorded, with no window. Requests rather than
     * people -- one visitor on five pages is five -- and automated traffic is in it. That is the
     * merchant screen's own definition of a visit (`MerchantAnalyticsFigures::visitsMeaning()`),
     * and the panel now says so. No window is introduced here: choosing one would change what the
     * operator is shown, not how it is computed.
     *
     * Like every method of this class it is NOT an authorization boundary. Its one caller is
     * `HomeController::handleSuperAdmin()`, gated as described on `topStoresByOrderValue()`.
     *
     * @return list<array{store_id: int, name: string, views: int}> most page views first
     */
    public static function topStoresByPageViews(MetricScope $scope): array
    {
        $counts = Visit::query()
            ->whereIn('store_id', $scope->storeIds())
            ->selectRaw('store_id, COUNT(*) as page_views')
            ->groupBy('store_id')
            ->orderByDesc('page_views')
            // The store id breaks a tie, so two stores level on views do not swap between requests.
            ->orderBy('store_id')
            ->limit(self::TOP_STORES)
            ->toBase()
            ->get();

        if ($counts->isEmpty()) {
            return [];
        }

        // One query, rather than the `Store::find()` per row the view used to run.
        $names = Store::query()->whereIn('id', $counts->pluck('store_id')->all())->pluck('name', 'id');

        $ranked = [];

        foreach ($counts as $row) {
            $storeId = (int) $row->store_id;

            // A store deleted between the two queries has nothing to be listed under.
            if (! isset($names[$storeId])) {
                continue;
            }

            $ranked[] = [
                'store_id' => $storeId,
                'name' => (string) $names[$storeId],
                'views' => (int) $row->page_views,
            ];
        }

        return $ranked;
    }

    /** @param list<int> $storeIds */
    private static function orders(array $storeIds, CarbonImmutable $now): CaveatedFigure
    {
        if ($storeIds === []) {
            return self::nothingYet(__('No store exists yet, so there is nothing to count.'));
        }

        $result = (new GrossMerchandiseValue())->for(
            MetricScope::stores($storeIds),
            self::recentWindow($now)
        );

        /*
         * GAP-152 — `CaveatedFigure::of()` AND NOT `::from($result, ...)`, WHICH WOULD BE WRONG HERE.
         *
         * The figure is `rowCount()`: a COUNT of orders. `GrossMerchandiseValue` attaches
         * `MetricCaveat::FLOAT_PRECISION` because the SUM it computes comes off `orders.final_price`,
         * and `MetricResult::make()` adds `MIXED_CURRENCY` when the rows span currencies -- both
         * qualify the money, neither qualifies the count, and this tile prints no money at all.
         * `from()` would therefore tell an operator that a whole number of orders "is stored at
         * limited precision", which is a caveat the figure's own basis does not support. GAP-217
         * made the same call for `_sales_stats`: "`Orders` and `Items ordered` are counts and
         * correctly carry no money caveat."
         */
        return CaveatedFigure::of(
            self::ltr(number_format($result->rowCount())),
            self::recentPeriod(),
            [],
            [__('Orders placed in every store, whatever their payment status. A count of orders is not a count of sales: an unpaid or cancelled order is counted here.')],
        );
    }

    /**
     * A HEADCOUNT OVER ALL ORDERS, which is what the label says and what the merchant screen's
     * tile of the same name means.
     *
     * `CustomerRetention(false)` and NOT its default. The default is `settledOnly = true`, an INNER
     * JOIN to `store_order_financials` on `payment_status = 'paid'` -- correct for a RETENTION rate
     * and wrong here, for two reasons found by review of the first version of this file:
     *
     *  1. It would make this a paid-only figure wearing a headcount's label, and it would silently
     *     contribute ZERO buyers for every store the ledger cannot vouch for -- the exact
     *     "that tenant sold nothing" misreading this class refuses elsewhere by excluding and
     *     counting such stores instead.
     *  2. `/analytics`'s own `Buyers` tile counts distinct `customer_id` on `orders` with no
     *     payment predicate at all. Two tiles with one label must mean one thing.
     *
     * The guest-order exclusion is disclosed by count, as the merchant tile does, because an order
     * with no customer account cannot be attributed to a person and so is in neither the numerator
     * nor the denominator of anything.
     *
     * @param  list<int>  $storeIds
     */
    private static function buyers(array $storeIds, CarbonImmutable $now): CaveatedFigure
    {
        if ($storeIds === []) {
            return self::nothingYet(__('No store exists yet, so there is nothing to count.'));
        }

        $figures = (new CustomerRetention(false))->for(
            MetricScope::stores($storeIds),
            self::recentWindow($now)
        );

        $meaning = [__('People who can be recognised again, counted once each across the whole platform. Every order is counted whatever its payment status. One person with accounts in two stores is counted in each, because nothing links the two accounts.')];
        $statedAs = [];

        if (($unattributed = (int) ($figures->notes()['orders_without_identifiable_customer'] ?? 0)) > 0) {
            /*
             * P05-16. THE SENTENCE HERE USED TO SAY THE OPPOSITE OF WHAT THE CODE DOES, and it was
             * found by `AnalyticsMessagesAreDeclaredTest` looking for something else entirely: it
             * was declared in neither language file, and reading it in order to translate it showed
             * what it actually said. What stood here was
             *
             *     __('Orders with no customer account, which cannot be attributed to a person and are counted here at all: :count.')
             *
             * Guest orders are EXCLUDED -- the docblock above says they are "in neither the
             * numerator nor the denominator of anything" -- so the disclosure beside the number told
             * the operator the reverse of the truth.
             *
             * It is now the sentence the merchant tile already uses, which is what the docblock
             * above claims ("as the merchant tile does") and was not true until now. Reusing the
             * declared key rather than fixing the wording of a new one also means the two tiles
             * cannot drift apart again.
             */
            $excluded = __('Orders with no customer account, excluded: :count.', [
                'count' => self::ltr(number_format($unattributed)),
            ]);

            $meaning[] = $excluded;

            /* GAP-152: `CustomerRetention` attaches `UNIDENTIFIED_CUSTOMERS_EXCLUDED` on exactly
               this count, and this sentence says HOW MANY where the vocabulary says "some". Guarded
               because a statement for a caveat the figure does not carry is an exception. */
            if (in_array(MetricCaveat::UNIDENTIFIED_CUSTOMERS_EXCLUDED, $figures->caveats(), true)) {
                $statedAs[MetricCaveat::UNIDENTIFIED_CUSTOMERS_EXCLUDED] = $excluded;
            }
        }

        /* The metric's own list, WHOLE -- `CustomerRetention` is not a `MetricResult`, so this is
           `of()`'s documented second door, and hand-picking a subset here is the per-view omission
           the carrier exists to prevent. */
        return CaveatedFigure::of(
            self::ltr(number_format($figures->identifiedCustomers())),
            self::recentPeriod(),
            $figures->caveats(),
            $meaning,
            $statedAs,
        );
    }

    /**
     * PER CURRENCY, NEVER SUMMED — decision 1 above.
     *
     * @param array{included: list<int>, excluded: list<int>, verifiedFrom: ?CarbonImmutable, allComplete: bool, undatedWithoutRow: int} $coverage
     */
    /**
     * P05-14 / P5-R13 -- REPEAT PURCHASE, ACROSS EVERY STORE THE LEDGER CAN VOUCH FOR.
     *
     * P05-14 says the operator sees "the same metrics" as a merchant. Counted, the merchant screen
     * carries THIRTEEN figures and this one carried FOUR, so nine were missing. This is the first
     * of them, and it is first because it needed no new machinery: the intersection `payments()`
     * already computes is exactly the window this needs.
     *
     * IT IS LEDGER-BOUND, WHICH IS WHY IT TAKES `$coverage` AND NOT A STORE LIST. The merchant's
     * own version reads `LedgerCoverage::forStore()` because `CustomerRetention`'s default basis is
     * SETTLED-ONLY -- paid orders -- and its docblock gives the reason: "a repeat rate computed
     * over orders nobody has confirmed were paid is not a retention figure". So the same three
     * cross-tenant rules this class states for money apply here too, and are applied the same way:
     * the window is the INTERSECTION (the latest verified start among the included stores), a store
     * the ledger cannot vouch for is EXCLUDED and COUNTED rather than silently dropped, and the
     * sentence about the intersection is printed only when a start date is actually shown.
     *
     * ONE EXTRA CAVEAT THAT THE MERCHANT VERSION DOES NOT NEED, and without it the figure would be
     * read as something it is not: nothing links one person's accounts in two stores, so this is a
     * rate over store-customer pairs, not over people. `buyers()` already says that of its count;
     * a RATE invites the misreading more strongly, because "35% of buyers came back" sounds like a
     * statement about human beings.
     *
     * @param  array{included: list<int>, excluded: list<int>, verifiedFrom: ?CarbonImmutable, allComplete: bool, undatedWithoutRow: int}  $coverage
     */
    private static function retention(array $coverage): CaveatedFigure
    {
        if ($coverage['included'] === []) {
            /* No metric ran, so there are no caveats to carry -- only the reason there is no
               figure, which is itself the whole disclosure. */
            return CaveatedFigure::of(null, __('not yet available'), [], [
                __('Repeat purchase is measured over the period the financial record can vouch for, and no store has such a period yet. Nothing is reconstructed.'),
            ]);
        }

        $window = $coverage['verifiedFrom'] === null
            ? MetricWindow::allTime()
            : MetricWindow::since($coverage['verifiedFrom']);

        $figures = (new CustomerRetention())->for(MetricScope::stores($coverage['included']), $window);
        $rate = $figures->repeatRate();

        $period = $coverage['verifiedFrom'] === null
            ? __('all time')
            : __('from :date', ['date' => $coverage['verifiedFrom']->isoFormat('D MMM YYYY')]);

        /* The metric's own list, WHOLE -- `of()`'s second door, as `buyers()` above. */
        $caveats = $figures->caveats();

        if ($rate === null) {
            return CaveatedFigure::of(null, $period, $caveats, [
                __('No order in this period belongs to a customer who could be recognised again, so there is nothing to divide by. Orders placed without a customer account cannot be attributed to a person.'),
            ]);
        }

        $notes = [
            __('Of :identified buyers who can be recognised again, :repeat ordered more than once. Counted over paid orders only: a repeat rate computed over orders nobody has confirmed were paid is not a retention figure.', [
                'identified' => self::ltr(number_format($figures->identifiedCustomers())),
                'repeat' => self::ltr(number_format($figures->repeatCustomers())),
            ]),
            __('One person with accounts in two stores is counted in each, because nothing links the two accounts: this is a rate over customers of a store, not over people.'),
        ];

        if ($coverage['excluded'] !== []) {
            $notes[] = __('Stores left out because their financial record cannot vouch for any period: :count.', [
                'count' => self::ltr(number_format(count($coverage['excluded']))),
            ]);
        }

        // Only when a start date is actually shown -- the same correction review made to payments().
        if (! $coverage['allComplete'] && $coverage['verifiedFrom'] !== null) {
            $notes[] = __('The period shown is the latest start among the stores included, because a rate across stores is only as complete as its least complete contributor.');
        }

        $statedAs = [];

        if (($unattributed = (int) ($figures->notes()['orders_without_identifiable_customer'] ?? 0)) > 0) {
            $excluded = __('Orders with no customer account, excluded: :count.', [
                'count' => self::ltr(number_format($unattributed)),
            ]);

            $notes[] = $excluded;

            if (in_array(MetricCaveat::UNIDENTIFIED_CUSTOMERS_EXCLUDED, $caveats, true)) {
                $statedAs[MetricCaveat::UNIDENTIFIED_CUSTOMERS_EXCLUDED] = $excluded;
            }
        }

        if (($unrowed = (int) ($figures->notes()['orders_without_ledger_row'] ?? 0)) > 0) {
            $missing = __('Orders with no financial record, which this basis cannot see: :count.', [
                'count' => self::ltr(number_format($unrowed)),
            ]);

            $notes[] = $missing;

            if (in_array(MetricCaveat::ENTITLEMENT_RECORD_INCOMPLETE, $caveats, true)) {
                $statedAs[MetricCaveat::ENTITLEMENT_RECORD_INCOMPLETE] = $missing;
            }
        }

        return CaveatedFigure::of(
            self::ltr(number_format($rate * 100, 2).'%'),
            $period,
            $caveats,
            $notes,
            $statedAs,
        );
    }

    private static function payments(array $coverage): array
    {
        if ($coverage['included'] === []) {
            return [
                'rows' => [],
                'period' => __('not yet available'),
                'hint' => __('No store has a financial record this view can read, so there is nothing to total. Nothing is reconstructed.'),
            ];
        }

        $window = $coverage['verifiedFrom'] === null
            ? MetricWindow::allTime()
            : MetricWindow::since($coverage['verifiedFrom']);

        $result = (new CollectedCustomerPayments())->for(MetricScope::stores($coverage['included']), $window);

        $byCurrency = $result->byCurrency();

        // Deterministic order, for the reason `profit()` records: `GROUP BY` guarantees none.
        ksort($byCurrency);

        $rows = [];

        foreach ($byCurrency as $currency => $amount) {
            $rows[] = [
                // Through MoneyText, which now holds the one definition of this label (FIN-SYM).
                'currency' => MoneyText::currencyLabel((string) $currency),
                'amount' => self::ltr(number_format($amount, 2)),
            ];
        }

        $notes = [__('Money actually collected, read from the financial record. Each currency is shown on its own line and the lines are NOT added together: converting them would need the exchange rate on each order\'s own date, and no such record exists.')];

        // The same row, the same silence, fixed in both tables at once -- see the helper.
        if (array_key_exists(MetricResult::UNKNOWN_CURRENCY, $byCurrency)) {
            $notes[] = self::unknownCurrencyRowNote();
        }

        if ($coverage['excluded'] !== []) {
            $notes[] = __('Stores left out because their financial record cannot vouch for any period: :count.', [
                'count' => self::ltr(number_format(count($coverage['excluded']))),
            ]);
        }

        /*
         * ONLY WHEN A START DATE IS ACTUALLY SHOWN. Found by review: a store can be included with
         * `isComplete()` false and `verifiedFrom()` null -- the state where every order the ledger
         * cannot see is UNDATED, for which `LedgerCoverage::window()` returns all-time. If that is
         * the only incomplete store, `$verifiedFrom` stays null, the period reads "all time", and
         * printing a sentence about "the latest start among the stores included" would describe a
         * date the reader cannot see, attached to a figure claiming coverage it does not have.
         */
        if (! $coverage['allComplete'] && $coverage['verifiedFrom'] !== null) {
            $notes[] = __('The period shown is the latest start among the stores included, because a total across stores is only as complete as its least complete contributor.');
        }

        /*
         * AND THE ORDERS THAT ARE INVISIBLE TO BOTH. An order with no financial row AND no date
         * cannot be placed inside or outside any window, so it narrows no period and is disclosed
         * nowhere else on this screen. The merchant screen reports its own; this reports the sum.
         */
        if ($coverage['undatedWithoutRow'] > 0) {
            $notes[] = __('Orders with no financial record and no date, which no period can include or exclude: :count.', [
                'count' => self::ltr(number_format($coverage['undatedWithoutRow'])),
            ]);
        }

        return [
            'rows' => $rows,
            'period' => $coverage['verifiedFrom'] === null
                ? __('all time')
                : __('from :date', ['date' => $coverage['verifiedFrom']->isoFormat('D MMM YYYY')]),
            'hint' => implode(' ', $notes),
        ];
    }

    /**
     * ORDERS BY CHANNEL, ACROSS TENANTS -- `GAP-162` / `P05-14`, the fourth and last counterpart a
     * mapping pass found buildable without an owner decision.
     *
     * NOT A VISIT BREAKDOWN, although it renders beside two of them. `orders.order_source` is
     * written by the WRITER that created the order, from a closed three-value vocabulary
     * (`Order::SOURCES`), and is never inferred afterwards -- which is exactly why this one needs
     * no row cap while `channels` and `campaigns` do: their buckets are VISITOR-AUTHORED, and what
     * a cap MEANS across tenants (one global top-N, or a bounded contribution per store) was the
     * product question `D-N41` and `D-N42` held -- decided on 2026-12-06 and recorded above the
     * cap constants, so both breakdowns now exist. **Those two ids were spelled `D-N39` and
     * `D-N40` here until that day and both were wrong**: `D-N40` was renumbered to `D-N42` on
     * 2026-11-24 because the id was already taken, and `D-N39` was never the referring-page
     * question at all. There was nothing to decide in THIS method either way, which is the half of
     * the sentence that was always true.
     *
     * THE STORE PREDICATE IS EXPLICIT AND IT DOES WORK. `Order` registers NO `StoreScope` and is
     * absent from `config/tenancy.php`'s `scoped_models` -- this file's own table of that records
     * it -- so nothing adds a `store_id` predicate for any principal. As with `devices` and
     * `visits` the `whereIn` earns its place for a row pointing at a store that no longer exists,
     * which `StoreController::destroy()` leaves behind; pinned by its own orphan-row test.
     *
     * ONE ORDERER, IN PHP, AND DELIBERATELY NO `orderByDesc` IN THE SQL. The fold below merges NULL
     * and the empty string AFTER any ordering the engine applied, and two absences can merge into a
     * bucket larger than the named one -- so SQL cannot decide the ranking. The merchant twin
     * records why there must be only one orderer rather than two: with both, reverting EITHER
     * leaves the other producing the right answer, so neither mutation can be caught and the
     * ordering reads as covered when only the pair is.
     *
     * AN UNRECOGNISED VALUE IS SHOWN, NOT DROPPED. `order_source` is a string column and
     * `Order::orderSourceLabel()` returns null outside its closed match, so a writer added later --
     * or a hand-edited row -- would otherwise vanish from a count whose label says "every order".
     * It is rendered with its stored value and the hint says the version has no name for it.
     *
     * THESE ARE ORDERS AND NOT VISITS, and that sentence is more load-bearing here than on the
     * merchant screen: this table sits directly beneath a cross-tenant page-view COUNT and a device
     * breakdown, and there is no link in this product between a page view and an order. Dividing
     * one by the other would invent a per-channel conversion rate -- which is also the figure
     * `D-N32` is open about.
     *
     * @param  list<int>  $storeIds
     * @return array{rows: list<array{label: string, count: string}>, period: string, hint: string}
     */
    private static function sources(array $storeIds, CarbonImmutable $now): array
    {
        if ($storeIds === []) {
            return [
                'rows' => [],
                'period' => __('not yet available'),
                'hint' => __('No store exists yet, so there is no channel breakdown. Nothing is estimated.'),
            ];
        }

        [$from, $to] = self::recentBounds($now);

        $rows = \App\Models\Order::query()
            ->selectRaw('order_source as bucket, COUNT(*) as total')
            ->whereIn('store_id', $storeIds)
            ->whereBetween('order_date', [$from, $to])
            ->groupBy('order_source')
            ->toBase()
            ->get();

        $buckets = [];

        foreach ($rows as $row) {
            $value = trim((string) ($row->bucket ?? ''));

            $buckets[$value] = ($buckets[$value] ?? 0) + (int) $row->total;
        }

        arsort($buckets);

        $out = [];
        $unrecognised = false;

        foreach ($buckets as $value => $count) {
            if ((string) $value === '') {
                $label = __('Channel not recorded (placed before this was tracked)');
            } else {
                $named = \App\Models\Order::orderSourceLabel((string) $value);

                if ($named === null) {
                    $unrecognised = true;
                    $label = __(':value (not a source this version knows)', ['value' => $value]);
                } else {
                    $label = $named;
                }
            }

            $out[] = ['label' => $label, 'count' => self::ltr(number_format($count))];
        }

        $notes = [
            __('Which path created each order across every store: the point of sale, a merchant entering it by hand, or the storefront. It is recorded by the writer when the order is created and is never inferred afterwards.'),
            __('These are ORDERS, not visits. There is no link in this product between a page view and an order, so these counts cannot be divided by the page-view figures above them to produce a rate per channel.'),
            __('It counts orders placed in this period whatever their payment status, and does not exclude orders later cancelled or refunded.'),
        ];

        if ($unrecognised) {
            $notes[] = __('One or more orders carry a source this version does not have a name for. They are shown with the stored value rather than left out of the count.');
        }

        return [
            'rows' => $out,
            'period' => self::recentPeriod(),
            'hint' => $out === []
                ? __('No orders were placed in this period, so there is no channel breakdown. Nothing is estimated.')
                : implode(' ', $notes),
        ];
    }

    /**
     * PAGE VIEWS, ACROSS TENANTS -- `GAP-162` / `P05-14`, the third counterpart.
     *
     * A COUNT IS NOT THE CONTESTED RATIO, which is why this shipped first and alone. `D-N32` /
     * `GAP-155` is open on conversion's BASIS -- `PHASE-05-METRIC-DEFINITIONS.md` §13 says
     * verbatim that the owner has not ruled, the requirement expects "visitors or sessions against
     * orders" while the tile divides by page views, and WITHDRAWING the tile is one of the
     * registered options. None of that is in question for the page-view count itself, which the
     * merchant screen has shown since P5-4b. **THE SECOND SENTENCE OF THIS PARAGRAPH SAID THE RATE
     * WAS "left alone" AND THAT IS NO LONGER TRUE:** `conversion()` ships as of 2026-12-06 on the
     * merchant screen's own already-shipped basis, inventing no definition and withdrawn with its
     * twin if `D-N32` answers (c). What that method had to solve was NOT the basis but the
     * denominator's per-store coverage, which is this tile's own disclosure one step further on.
     *
     * TWO QUERIES, BOTH AGGREGATES, NO ROW EVER LOADED. That is a standing constraint on this
     * screen rather than a preference: `Most Popular Store` used to read the store id of EVERY row
     * of the visit log into PHP and was rewritten for exactly this reason (`P5-R3b`). The second
     * query returns at most one row per store, which is the bound this whole screen already has.
     * `PlatformAnalyticsScreenTest::test_no_query_reads_visit_rows_into_php` asserts it on the SQL,
     * because a `get()` that looks bounded is only bounded by today's data.
     *
     * THE STORE PREDICATE IS EXPLICIT AND IT DOES WORK. `shetabit_visits` is not in
     * `config/tenancy.php`'s `scoped_models`, so `StoreScope` adds no predicate for anybody --
     * operator included. On the `devices` slice the equivalent `whereIn` SURVIVED deletion against
     * the whole suite, because `$storeIds` IS every store for any ordinary fixture; it earns its
     * place only for a row pointing at a store that no longer exists, which
     * `StoreController::destroy()` leaves behind. Pinned here by its own orphan-row test.
     *
     * COVERAGE IS TWO DIFFERENT QUESTIONS ON THIS SIDE, AND NEITHER IS THE LEDGER'S.
     *
     *   1. WHEN DID ATTRIBUTION BEGIN? Visit rows carried no `store_id` at all until the
     *      attribution fix of 2026-11-20 (`SanitisedVisitor`'s docblock) and nothing backfills
     *      them, so each store has its own first attributed view. Across tenants the honest start
     *      is the LATEST of them, for the same reason `verifiedFrom` is the latest among the
     *      included stores: a total across stores is only as covered as its least-covered
     *      contributor. Taking the earliest would claim coverage the newest store does not have.
     *      It is computed over ALL TIME and not over the window, because the question is when
     *      recording started, not what happened lately.
     *   2. WHICH STORES HAVE NEVER LOGGED ONE? Those have no start date at all, and their zero
     *      cannot be told apart from "their views were never recorded". So they are COUNTED AND
     *      DISCLOSED rather than folded into the figure -- the same choice `payments()` makes for
     *      a store whose ledger can vouch for nothing.
     *
     * THE SENTENCES ARE CONDITIONAL, and that is deliberate. `VisitCoverage::partialPeriodNote()`
     * on the merchant side records the reasoning: a permanent "data may be incomplete" note on every render is not
     * a disclosure, it is wallpaper -- merchants stop reading it and the real warning loses its
     * meaning. So the attribution sentence appears only when the window actually reaches back past
     * the start, and the never-logged sentence only when such a store exists.
     *
     * IT DOES NOT RE-SCOPE THE FIGURE. The window stays the screen's own 30 days and the sentence
     * says which part of it has data. Silently narrowing the period to the covered one would make
     * this tile disagree with the Orders tile beside it, and which of the two is wanted is a
     * product question; saying nothing is wrong under either answer, which is why this is the part
     * that ships without one.
     *
     * @param  list<int>  $storeIds
     */
    private static function visits(array $storeIds, CarbonImmutable $now, array $attribution): CaveatedFigure
    {
        if ($storeIds === []) {
            return self::nothingYet(__('No store exists yet, so there is nothing to count.'));
        }

        [$from, $to] = self::recentBounds($now);

        /*
         * THE TWO READS THIS METHOD USED TO ISSUE ARE NOW `visitAttribution()`'s, and the move is
         * not tidying: the remainder row on the two visitor-authored breakdowns is this window's
         * page-view total minus what their own rows hold, and the conversion rate's numerator is
         * restricted to the stores named here. Three figures reading the log separately is how one
         * of them comes to contradict this tile. Neither statement nor either number changed.
         */
        $visits = $attribution['visits'];
        $attributedFrom = $attribution['latestStart'];
        $withoutAnyView = $attribution['withoutAnyView'];

        $notes = [self::visitsMeaning()];

        if ($visits > 0 && $attributedFrom !== null && $attributedFrom->startOfDay()->greaterThan($from->startOfDay())) {
            $notes[] = __('Page views are attributed to individual stores only from :date, the latest start among the stores that have logged one, so this period is only partly covered. Earlier visits were not attributed to any store and cannot be counted here.', [
                // `isoFormat` so the month name is translated, with the locale passed explicitly
                // rather than relying on Carbon's global one; `ltr()` because an unwrapped
                // Western-digit date reorders itself inside an Arabic sentence.
                'date' => self::ltr($attributedFrom->locale(app()->getLocale())->isoFormat('D MMM YYYY')),
            ]);
        }

        if ($withoutAnyView > 0) {
            $notes[] = __('Stores that have never logged a page view: :count. A zero from them cannot be told apart from a store whose views were never recorded, so they are counted here rather than folded into the figure.', [
                'count' => self::ltr(number_format($withoutAnyView)),
            ]);
        }

        /* A COUNT OF REQUESTS, so no money caveat applies; the two things that limit it -- when
           attribution began, and the stores that have logged nothing -- are stated above and are
           not `MetricCaveat` keys, because the vocabulary has none for page-view coverage. Adding
           one would be a claim this slice has not measured a basis for. */
        return CaveatedFigure::of(
            self::ltr(number_format($visits)),
            self::recentPeriod(),
            [],
            $notes,
        );
    }

    /**
     * ESTIMATED GROSS PROFIT, ACROSS TENANTS -- `GAP-162` / `P05-14`, the second counterpart.
     *
     * THE DEFINITION IS NOT RE-DECIDED HERE. It is `StoreRevenueMargin(true)`, the same metric and
     * the same `settledOnly` flag `/finance` and `/analytics` pass through
     * `FinanceLedgerFigures::forStore()`. Sales value minus product cost for orders that have been
     * PAID, dated on the day they were paid. Nothing about what profit MEANS changes by being read
     * across stores -- only the scope does -- which is the whole reason this screen goes through
     * the metric layer instead of writing its own query.
     *
     * AND THE METRIC ALREADY GROUPS BY CURRENCY, so this needed no change to it: `Metric::
     * sumByCurrency()` emits one row per `store_order_financials.currency_code` for the whole
     * scope in ONE statement, and `Metric::financials()` takes the whole scope. A mapping pass
     * measured that and it held.
     *
     * NO TWO *NAMED* CURRENCIES ARE EVER ADDED, and the qualifier is a CORRECTION to what this
     * paragraph said when it was written ("CURRENCIES ARE NEVER ADDED", full stop). An independent
     * financial review refuted it by execution: the `UNKNOWN_CURRENCY` row really does add amounts
     * from stores whose currency settings differ, because `MetricResult` collapses every
     * unparseable value into one key. The row is now disclosed rather than silently trusted -- see
     * `unknownCurrencyRowNote()`, which carries the measurement.
     *
     * `total()` is not called. The stated reason was also imprecise: it throws only on MORE THAN
     * ONE bucket, so on a single-currency platform it would return happily. It is not called
     * because the answer it would give on a multi-currency platform does not exist, and a method
     * whose correctness depends on how many tenants happen to share a currency is not one a screen
     * should call. Each currency is its own row, exactly as `payments()` does. No historical FX
     * record exists in this schema (`currency_rates` holds CURRENT rates and nothing stamps a rate
     * onto an order), so a converted cross-currency profit would be a number with no defensible
     * basis.
     *
     * A PROFIT CAN BE NEGATIVE, and that is why the amount keeps its bidi isolate. Measured and
     * recorded in `FinanceLedgerFigures`: in an Arabic page an unisolated negative renders as
     * "USD 20.00-", with the sign after the number.
     *
     * NO `MoneyTile::normalise()` / `MoneyText::buckets(..., true)` HERE, deliberately, and this is
     * the one place this figure differs from its merchant twin. (It read `realBuckets()` -- the
     * private wrapper in `FinanceLedgerFigures` that went with the `MoneyTile` extraction; the
     * dropping is `MetricResult::withoutEmptyCurrencies()`, which `normalise()` calls.) That
     * normalisation drops any bucket whose amount rounds to zero, which is right for a LEDGER tile -- a currency nothing was ever paid in
     * should not make a figure look mixed. Across many stores a currency whose NET profit is
     * approximately zero is a MEANINGFUL statement rather than a rounding artefact: it says that
     * tenant group broke even. `payments()` also iterates `byCurrency()` raw -- CORRECTED: this
     * paragraph used to say it does so "for the same reason", and `payments()` records no reason at
     * all, so a motive was being attributed to another function that the other function does not
     * state. What is true is that both skip the helper, and the half of it that IS needed -- the
     * `ksort()` -- is now done explicitly in both.
     *
     * COVERAGE IS THE SHARED INTERSECTION, unchanged: included stores are those whose ledger can
     * vouch for some period, the window is dated from the LATEST `verifiedFrom` among them because
     * a total across stores is only as covered as its least-covered contributor, and a store that
     * can vouch for nothing is EXCLUDED AND COUNTED rather than contributing a zero that would
     * read as "that tenant made no profit".
     *
     * THE COST CAVEAT IS A SECOND, DIFFERENT COVERAGE QUESTION and is carried separately.
     * `LedgerCoverage` answers "does the ledger have a row"; it does not answer "does that row
     * have a cost". `COST_UNKNOWN` / `notes()['rows_without_cost']` is the only signal for the
     * second, it is scope-wide, and it is a COUNT OF ROWS and not an amount -- so the sentence
     * says how many orders, names no money, and does not say which stores.
     *
     * @param  array{included: list<int>, excluded: list<int>, verifiedFrom: ?CarbonImmutable, allComplete: bool, undatedWithoutRow: int}  $coverage
     * @return array{rows: list<array{currency: string, amount: string}>, period: string, hint: string}
     */
    private static function profit(array $coverage): array
    {
        if ($coverage['included'] === []) {
            return [
                'rows' => [],
                'period' => __('not yet available'),
                'hint' => __('No store has a financial record this view can read, so there is nothing to total. Nothing is reconstructed.'),
            ];
        }

        $window = $coverage['verifiedFrom'] === null
            ? MetricWindow::allTime()
            : MetricWindow::since($coverage['verifiedFrom']);

        $result = (new StoreRevenueMargin(true))->for(MetricScope::stores($coverage['included']), $window);

        $byCurrency = $result->byCurrency();

        /*
         * SORTED BY KEY, which is the one thing skipping `MoneyText::buckets()` cost that had to be
         * put back. `byCurrency()`'s order is the order `Metric::sumByCurrency()` iterated the raw
         * `GROUP BY` result set in, and MySQL guarantees no `GROUP BY` ordering -- SQLite happens to
         * return it sorted, which is exactly why a test could not see this. An operator's currency
         * rows would reorder between page loads and between engines. `buckets()`'s own `ksort()`
         * carries the same note; this reproduces that half of it without the zero-dropping half.
         */
        ksort($byCurrency);

        $rows = [];

        foreach ($byCurrency as $currency => $amount) {
            $rows[] = [
                'currency' => MoneyText::currencyLabel((string) $currency),
                'amount' => self::ltr(number_format($amount, 2)),
            ];
        }

        /*
         * "ACROSS THE STORES INCLUDED", not "across every store". Found by review: the scope is
         * `$coverage['included']` and the first version of this sentence said "every store", which
         * the excluded-store sentence further down then contradicted -- a reader who stops at the
         * figure has been told something the code does not do.
         *
         * THE TAX CLAUSE IS THE MERCHANT TILE'S, and dropping it was a disclosure regression the
         * review caught against a check that already exists:
         * `tests/Support/Security/bin/verify-metric-layer-on-mysql.php` asserts the merchant hint
         * carries it, under the name "and says what it leaves out TRUTHFULLY".
         * `StoreRevenueMargin`'s docblock records why (`GAP-213(d)`): `EXCLUDES_SHIPPING_AND_TAX` is
         * only half true, because a store whose `TaxOption price_type` is `inclusive` has the tax
         * inside `product_price` and therefore inside `gross_profit`. `TaxOption` is PER STORE, so
         * the cross-tenant figure can mix tax-bearing and tax-free margins INSIDE ONE CURRENCY ROW
         * -- a blend the merchant figure never had to make, and the sentence that warns of it is
         * the one that had been left out.
         */
        $notes = [
            __('Sales value minus product cost for orders that have been paid, counted on the day they were paid, across the stores included below. Shipping is not included. Each currency is shown on its own line and the lines are NOT added together: converting them would need the exchange rate on each order\'s own date, and no such record exists.'),
            __('If a store enters its prices with tax included, that tax is part of its sales value, and stores on this screen may be set either way -- so one currency row can combine margins measured with tax and without it.'),
        ];

        if (array_key_exists(MetricResult::UNKNOWN_CURRENCY, $byCurrency)) {
            $notes[] = self::unknownCurrencyRowNote();
            $notes[] = __('For this figure that matters more than for money collected: a margin can be negative, so adding two currencies in that row can show a loss where one currency gained and another lost.');
        }

        $withoutCost = (int) ($result->notes()['rows_without_cost'] ?? 0);

        if ($withoutCost > 0) {
            $notes[] = __('At least :count paid orders across all stores have no product cost on record, so their profit may be overstated. Orders that mix products with and without a cost price are not counted here.', [
                'count' => self::ltr(number_format($withoutCost)),
            ]);
        }

        if ($coverage['excluded'] !== []) {
            $notes[] = __('Stores left out because their financial record cannot vouch for any period: :count.', [
                'count' => self::ltr(number_format(count($coverage['excluded']))),
            ]);
        }

        if (! $coverage['allComplete'] && $coverage['verifiedFrom'] !== null) {
            $notes[] = __('The period shown is the latest start among the stores included, because a total across stores is only as complete as its least complete contributor.');
        }

        if ($coverage['undatedWithoutRow'] > 0) {
            $notes[] = __('Orders with no financial record and no date, which no period can include or exclude: :count.', [
                'count' => self::ltr(number_format($coverage['undatedWithoutRow'])),
            ]);
        }

        return [
            'rows' => $rows,
            'period' => $coverage['verifiedFrom'] === null
                ? __('all time')
                : __('from :date', ['date' => $coverage['verifiedFrom']->isoFormat('D MMM YYYY')]),
            'hint' => implode(' ', $notes),
        ];
    }

    /**
     * EXACTLY THE MERCHANT SCREEN'S WINDOW, which is the point of the constant.
     *
     * The first version of this file used `MetricWindow::since($now->subDays(30))`. Found by
     * review: `applyTo()` widens `from` with `startOfDay()` and applies NO upper bound when `to`
     * is null, so that window spanned THIRTY-ONE calendar days under a "last 30 days" label and
     * admitted future-dated orders -- which `LedgerCoverage` records can legitimately exist, since
     * `order_date` can be stamped up to 5.5 hours ahead. The same store's order count therefore
     * differed between `/analytics` and `/platform/analytics`, contradicting this class's own
     * reason for reusing the metric layer.
     */
    /**
     * DEVICES, ACROSS TENANTS -- `GAP-162` / `P05-14`, the first of the four counterparts a
     * mapping pass found genuinely buildable without an owner decision.
     *
     * IT IS A BREAKDOWN, NOT A TILE, so its shape is `{rows, period, hint}` and NOT the
     * `{value, period, hint}` every other figure on this screen returns. That difference is the
     * whole reason `nothingYet()` is not used for the empty case below: it has no `rows` key, and
     * a consumer looping `$figure['rows']` would fatal on it.
     *
     * THE EMPTY-SCOPE GUARD IS FIRST AND IS LOAD-BEARING. `MetricScope`'s constructor THROWS on an
     * empty store list ("an empty scope would compile to 0 = 1"), and every figure on this screen
     * opens with this branch. This one does not even reach a scope -- it reads `Visit` directly,
     * as `topStoresByPageViews()` does -- but the branch stays, because a platform with no stores
     * must render a breakdown-shaped empty rather than an exception or a missing key. A mapping
     * pass omitted this guard from all four of its proposals, which is the one omission that
     * would have shipped red.
     *
     * THE SAME FOLD AS THE MERCHANT TILE, FOR THE SAME MEASURED REASON. SQL `GROUP BY device`
     * treats NULL and `''` as TWO groups, so a naive loop emits two rows both labelled "Device not
     * recorded" with a count each -- a reader takes one absence for two devices and neither count
     * for the real one. `MerchantAnalyticsFigures::devices()` records that measurement; this
     * repeats the fold rather than the defect.
     *
     * NO ROW CAP, DELIBERATELY, and this is the one presentation choice worth stating. The two
     * attribution breakdowns (`channels`, `campaigns`) are blocked on owner decisions `D-N39` and
     * `D-N40` precisely because their buckets are VISITOR-AUTHORED and a cross-tenant cap is a
     * product question. `device` is written by the visitor library from a parsed user agent, not
     * chosen by a visitor, so its vocabulary is closed in practice and capping it would drop real
     * buckets to solve a problem this column does not have. The column IS declared `text`, so an
     * unbounded tail is theoretically reachable -- a property this side SHARES with the merchant
     * tile rather than one it introduces, recorded so that if it is ever capped, both sides are
     * capped together and keep agreeing.
     *
     * TENANCY: `whereIn('store_id', ...)` over the ids `forPlatform()` resolved from `Store`, the
     * same predicate `topStoresByPageViews()` uses. `Visit` carries no global scope, which is
     * exactly why the predicate is explicit.
     *
     * @param  list<int>  $storeIds
     * @return array{rows: list<array{label: string, count: string}>, period: string, hint: string}
     */
    private static function devices(array $storeIds, CarbonImmutable $now): array
    {
        [$from, $to] = self::recentBounds($now);

        if ($storeIds === []) {
            return [
                'rows' => [],
                'period' => __('not yet available'),
                'hint' => __('No store exists yet, so there is nothing to count.'),
            ];
        }

        /*
         * THROUGH THE SHARED READER, which this statement used to be. `groupedVisits()` issues the
         * same store predicate, the same window, the same projection and the same ordering for all
         * four visit breakdowns on this screen -- it was extracted FROM here when the second one
         * arrived, so the SQL is unchanged and the column allowlist is now checked.
         */
        $grouped = self::groupedVisits($storeIds, $from, $to, 'device');

        $buckets = [];

        foreach ($grouped as $row) {
            $label = self::deviceKey($row->bucket ?? null);

            $buckets[$label] = ($buckets[$label] ?? 0) + (int) $row->total;
        }

        arsort($buckets);

        $rows = [];

        foreach ($buckets as $label => $count) {
            $rows[] = [
                'label' => self::deviceLabel((string) $label),
                'count' => self::ltr(number_format($count)),
            ];
        }

        return [
            'rows' => $rows,
            'period' => self::recentPeriod(),
            'hint' => __('Page views across every store, grouped by the device the visitor used. It counts requests rather than people, and a device is recorded only when the visit log could determine one.'),
        ];
    }

    /**
     * LOYALTY POINT MOVEMENTS, ACROSS TENANTS -- `P05-14` / `P05-11` / `MKT-005`, §17.
     *
     * THE FOURTH INSTANCE OF ONE RECORDED OMISSION, AND THE REASON IT IS WORTH NAMING. `P05-14`'s
     * requirement is *"the SAME metrics across tenants"*, and this pair of screens has lost a
     * figure at the merchant/operator boundary three times already: the campaign breakdown reached
     * the screen and not the file, `retention` repeated it, and the operator screen went for two
     * days without a `retention` counterpart its merchant twin had. `MerchantAnalyticsFigures::
     * loyalty()` shipped on 2026-11-29 under `P05-11` and `forPlatform()` had no loyalty key, so
     * the operator could not see across tenants a programme that moves customers' balances.
     *
     * WHY THIS COUNTERPART IS BUILDABLE WHILE THREE OTHERS ARE NOT, which is the one judgement in
     * it. `P05-14`'s Gap splits the groups with no operator counterpart into *owner decision first*
     * -- `conversion` (`D-N32`: the basis has never been accepted), `channels` and `campaigns`
     * (`D-N41` / `D-N42`: what a row cap MEANS across tenants decides the SQL) -- and *blocked by a
     * data gate* (`redemptions`: `order_coupon_details` carries no `store_id`). **Loyalty is in
     * neither class**, and could not have been: it did not exist when that split was measured.
     * Nothing here needs a decision, because nothing here is new:
     *
     *   - `LoyaltyPointActivity` already takes a {@see MetricScope} as a REQUIRED first parameter
     *     and applies it in the same expression that names the table, so widening the scope is the
     *     whole of the change -- no query is written here.
     *   - The six quantities are COUNTS and POINT TOTALS. There is no currency column on
     *     `loyalty_point_transactions` at all, so decision 1 of this class (money is reported per
     *     currency and never summed) does not arise, and no cross-store total can be dishonest for
     *     want of an exchange rate.
     *   - §17 already states what the log cannot answer -- gross points redeemed, the money value
     *     of a point, total points outstanding -- and those statements travel through the metric's
     *     own caveats rather than being re-worded here. **No figure is redefined on this screen's
     *     authority**, which is the thing engineering may not do: a figure is a claim, and §17 is
     *     where the claim is written.
     *
     * THE LEDGER IS NOT CONSULTED, AND THAT IS NOT AN OVERSIGHT. `payments()`, `profit()` and
     * `retention()` take `$coverage` because they read `store_order_financials` and a sum is only
     * as covered as its least-covered contributor. A loyalty movement is a FOURTH record (§17 /
     * `LoyaltyPointActivity`'s own docblock on why it is not a `Metric` subclass): it carries no
     * order total and no payment state, so `LedgerCoverage` says nothing whatever about whether it
     * was logged. Its coverage question is answered by the log itself, through
     * `LoyaltyPointFigures::observedFrom()` and the `LOYALTY_LOG_COVERAGE` caveat.
     *
     * SO THE SCOPE IS EVERY STORE, NOT THE LEDGER'S INCLUDED SET -- a store excluded from the money
     * figures for want of a financial record may still run a loyalty programme, and leaving it out
     * would under-report the platform's movements for a reason that has nothing to do with points.
     *
     * NOTHING OBSERVED IS NOT A ZERO, the same distinction the merchant panel draws: a platform
     * whose log has never seen a movement has no figure, and printing six confident zeroes would
     * say the programme ran and did nothing. The two zero branches below are the no-store case
     * (`MetricScope::stores([])` THROWS -- `whereIn('store_id', [])` compiles to `0 = 1`) and the
     * nothing-ever-logged case, and they are different facts.
     *
     * THE ROW LABELS ARE THE MERCHANT PANEL'S OWN STRINGS, deliberately: the same quantity under
     * the same name on both screens, so the operator and the merchant cannot read two names for
     * one figure, and so the Arabic is one translation rather than two.
     *
     * @param  list<int>  $storeIds
     * @return array{rows: list<array{label: string, count: string}>, period: string, hint: string}
     */
    private static function loyalty(array $storeIds, CarbonImmutable $now): array
    {
        [$from, $to] = self::recentBounds($now);

        if ($storeIds === []) {
            return [
                'rows' => [],
                'period' => __('not yet available'),
                'hint' => __('No store exists yet, so there is no loyalty programme and nothing to measure.'),
            ];
        }

        $figures = (new LoyaltyPointActivity())->for(
            MetricScope::stores($storeIds),
            MetricWindow::between($from, $to),
        );

        if (! $figures->hasObserved()) {
            /*
             * TWO CAUSES, TWO SENTENCES, as the merchant twin already does -- this printed ONE for
             * both, and an independent review of the slice caught it. `balance_observable` is the
             * vendored `customers.total_club_point` column read through `LoyaltyBalance`: with it
             * absent, no balance can move and no movement could ever have been logged, so a
             * sentence about what the log has seen asserts something about a log that is beside the
             * point. The wording is the merchant sentence with "this store" widened, because
             * `LoyaltyBalance::available()` is `Schema::hasColumn()` -- an INSTALLATION-wide fact,
             * not a per-store one, so across tenants the honest subject is the platform.
             *
             * ONE RESIDUAL, NAMED RATHER THAN PAPERED OVER: `LoyaltyPointActivity::for()` also
             * returns the nothing-observed state when the LOG TABLE itself is absent
             * (`LoyaltyLedger::available()` is `Schema::hasTable()`), and that case still gets the
             * movement sentence below. It is not folded in here because the metric's `notes()`
             * exposes the balance substrate only, and asking `LoyaltyLedger` a second time from
             * this surface would put two answers to "is it installed" in the application -- which
             * is the thing `notes()`'s own docblock says it exists to prevent. It is bounded: that
             * table is first-party, so the state is reachable only before its migration has run.
             */
            $reason = ($figures->notes()['balance_observable'] ?? false) === true
                ? __('No loyalty point movement has been recorded for any store yet, so there is nothing to measure. Movements are recorded from when the log first sees one, and earlier history is not reconstructed.')
                : __('The loyalty points programme is not installed on this platform, so there are no points and no history to show.');

            return [
                'rows' => [],
                'period' => self::recentPeriod(),
                'hint' => $reason,
            ];
        }

        /*
         * THE MEANING SENTENCES. The second is the merchant panel's own claim with "this store"
         * widened to every store and nothing else changed: a point's money value is read from the
         * store's settings at the moment of an order and recorded against no movement, so across
         * tenants it is not merely unrecorded but would need a different rate per store. The
         * conclusion is the same and is §17's, so it is stated in §17's terms.
         */
        $notes = [
            __('Movements of shoppers\' loyalty point balances across every store, read from the movement log.'),
            __('Points are not money here: what a point is worth as a discount is set per store at the moment of an order and is not recorded against the movement, so no money figure is shown.'),
            __('A discount applied without reducing a balance moves nothing, so it is not counted as points spent.'),
        ];

        $statedAs = [];

        /*
         * ANSWERED WITH THE ACTUAL DATE, and guarded for the reason the merchant panel records at
         * its own: the carrier REFUSES a statement for a caveat the figure does not carry, and on a
         * rendered screen that refusal is an HTTP 500. Across tenants the date is the EARLIEST
         * movement any store logged -- the opposite convention from `payments()`'s latest
         * `verifiedFrom`, and for a different question: this says from when the log holds anything
         * at all, not from when every contributor is covered. A store that installed the programme
         * later contributes nothing before its own first movement, which is what the sentence says.
         */
        if ($figures->hasCaveat(MetricCaveat::LOYALTY_LOG_COVERAGE)) {
            $statedAs[MetricCaveat::LOYALTY_LOG_COVERAGE] = __('Recorded from :date, the earliest movement any store logged; earlier movements are not included and are not reconstructed.', [
                'date' => self::ltr($figures->observedFrom()->toDateString()),
            ]);
        }

        $disclosure = CaveatedFigure::forFigures(self::recentPeriod(), $figures->caveats(), $notes, $statedAs);

        return [
            'rows' => [
                ['label' => __('Points awarded'), 'count' => self::ltr(number_format($figures->pointsAwarded(), 2))],
                ['label' => __('Net change in points'), 'count' => self::ltr(number_format($figures->netMovement(), 2))],
                ['label' => __('Times points were spent'), 'count' => self::ltr(number_format($figures->spendMovements()))],
                /*
                 * `MKT-006` — THE SEVENTH ROW, AND IT IS HERE SO THAT THE CLASSIFICATIONS STILL ADD UP.
                 *
                 * `RewardPointReversal` introduced a fourth class of movement. Without these two
                 * rows a cancelled order would raise `movements` and move `netMovement` while none
                 * of the classified counts changed, which is the `ANA-007` shape: a figure a
                 * merchant can see moving with nothing on the screen that says why.
                 *
                 * Points first, then the count, matching the award rows above: a quantity to two
                 * places and a "times" integer beside it.
                 */
                ['label' => __('Points taken back when an order was undone'), 'count' => self::ltr(number_format($figures->pointsTakenBack(), 2))],
                ['label' => __('Times points were taken back'), 'count' => self::ltr(number_format($figures->reversalMovements()))],
                ['label' => __('Customers whose balance changed'), 'count' => self::ltr(number_format($figures->customers()))],
                ['label' => __('Movements where an award and a redemption were combined'), 'count' => self::ltr(number_format($figures->movementsWithARedemptionClaim()))],
                ['label' => __('Changes with no recorded cause'), 'count' => self::ltr(number_format($figures->unexplainedMovements()))],
            ],
            'period' => self::recentPeriod(),
            'hint' => $disclosure->hint(),
        ];
    }

    /**
     * `P05-14` / `D-N41` — THE CAPS ON THE VISITOR-AUTHORED BREAKDOWNS, AND THE DECISION BEHIND THEM.
     *
     * `channels`, `deviceChannels` and `campaigns` group by strings a VISITOR influences -- a
     * referring host, a campaign tag -- so the bucket count is unbounded, and the merchant twins
     * each read a bounded number of groups. `D-N41` asked what such a cap MEANS when every
     * tenant's tail arrives on one screen, and offered three answers: (a) one global top-N, which
     * lets a store with a long tail crowd the smaller ones out of the list entirely; (b) a bounded
     * contribution per store, then ranked, which no single query produces and whose total matches
     * nothing; (c) no cap, with the tail grouped as *Other*.
     *
     * **DECIDED 2026-12-06, under this session's authority to decide a product default rather than
     * leave an approved requirement unbuilt: (c), read as a GLOBAL RANKING WITH THE REMAINDER AS A
     * ROW.** The operator's question is a platform question, so the ranking is the platform's own
     * and not an aggregation of per-store lists; (b) is refused because a figure assembled from
     * per-store allowances is a number no query can reproduce, which is the kind of aggregate this
     * whole metric layer exists to refuse. What (a) alone loses is the tail -- and that loss is
     * recoverable: the platform's page-view total for the window is known independently, so
     * everything below the cap is carried in one *All other* row and the column still adds up to
     * it. A store crowded out of the ranking is therefore still COUNTED rather than silently
     * absent, which is the same choice `payments()` makes for a store the ledger cannot vouch for.
     *
     * THE REMAINDER IS COMPUTABLE FOR TWO OF THE THREE AND NOT FOR THE THIRD, and the asymmetry is
     * stated rather than smoothed over. `channels` and `deviceChannels` partition every page view
     * in the window, so the remainder is the window's page-view count minus what the rows hold.
     * `campaigns` counts only the views that arrived carrying a tag, and how many of those lie
     * beyond the cap cannot be known without reading past it -- so that panel keeps the merchant
     * twin's sentence naming the cap instead of inventing a remainder row.
     *
     * The numbers are the merchant screen's own, deliberately: the same cap on both screens means
     * the same thing, and a wider one here would make the operator's list and a merchant's list
     * disagree about which referrers are frequent for reasons of arithmetic rather than traffic.
     */
    private const MAX_REFERER_ROWS = 500;

    private const MAX_DEVICE_CHANNEL_ROWS = 500;

    private const MAX_CAMPAIGN_URL_ROWS = 500;

    /**
     * THE COLUMNS OF THE VISIT LOG THIS SCREEN MAY GROUP BY -- a closed list, because the value is
     * interpolated into `selectRaw` and `groupBy`. No caller passes anything but a literal; the
     * guard is for the next one. `store_id` is groupable HERE and is not on the merchant twin's
     * list, for the reason `campaigns()` gives: one tenant's figure needs no store axis.
     */
    private const GROUPABLE_VISIT_COLUMNS = ['store_id', 'device', 'platform', 'browser', 'referer', 'url'];

    /**
     * ONE GROUPED, WINDOWED, AGGREGATE READ OF THE VISIT LOG ACROSS TENANTS.
     *
     * FOUR CALLERS AND ONE QUERY, which is why it exists. `devices()` held this statement inline
     * while it was the only visit breakdown on the screen; `channels`, `campaigns` and the
     * device-by-channel cross-tab need the same store predicate, the same window and the same
     * column allowlist, and a second copy of any of the three is how two tables on one screen come
     * to describe different populations. The merchant twin consolidated for the same reason.
     *
     * THE STORE PREDICATE IS EXPLICIT AND IT IS THE ONLY ONE. `shetabit_visits` is not in
     * `config/tenancy.php`'s `scoped_models`, so `StoreScope` adds nothing for any principal --
     * operator included -- and `null_tenant => 'open'` means an absent tenant would widen rather
     * than narrow. `whereIn` on the operator's own store list is therefore load-bearing for one
     * case and one only: a visit row pointing at a store that no longer exists, which
     * `StoreController::destroy()` leaves behind. Its own orphan-row test pins it, because against
     * any ordinary fixture `$storeIds` IS every store and deleting the predicate changes nothing.
     *
     * ALWAYS AN AGGREGATE, NEVER A ROW. `PlatformAnalyticsScreenTest::
     * test_no_query_reads_visit_rows_into_php` asserts that every statement this screen issues
     * against the visit log carries one, and the reason is the panel this screen replaced: *Most
     * Popular Store* read the store id of EVERY visit row into PHP to count five numbers.
     *
     * THE PRE-FILTER NAMES ITS OWN COLUMN, which is the one place this differs from the merchant
     * twin. There the filter is applied to the first grouped column and more than one column is
     * refused, because "any or all of them" is a question nobody asked. Here `campaigns()` groups
     * by `store_id` AND `url` while filtering on `url` alone, so the question IS asked -- and it is
     * answered by making the caller say which column rather than by an implicit position.
     *
     * @param  list<int>  $storeIds
     * @param  string|list<string>  $column
     * @return list<object>
     */
    private static function groupedVisits(
        array $storeIds,
        CarbonImmutable $from,
        CarbonImmutable $to,
        string|array $column,
        ?int $limit = null,
        ?string $contains = null,
        ?string $containsColumn = null,
    ): array {
        $columns = is_array($column) ? array_values($column) : [$column];

        if ($columns === []) {
            throw new \InvalidArgumentException('visits cannot be grouped by nothing');
        }

        $projection = [];

        foreach ($columns as $index => $name) {
            if (! in_array($name, self::GROUPABLE_VISIT_COLUMNS, true)) {
                throw new \InvalidArgumentException('visits cannot be grouped by '.$name);
            }

            $projection[] = $name.' as '.(count($columns) === 1 ? 'bucket' : 'bucket'.$index);
        }

        $query = Visit::query()
            ->whereIn('store_id', $storeIds)
            ->whereBetween('created_at', [$from, $to])
            ->selectRaw(implode(', ', $projection).', COUNT(*) as total')
            ->groupBy($columns)
            ->orderByDesc('total')
            ->toBase();

        if ($contains !== null) {
            if ($containsColumn === null || ! in_array($containsColumn, $columns, true)) {
                throw new \InvalidArgumentException('a visit pre-filter names one of the grouped columns');
            }

            $query->where($containsColumn, 'like', $contains);
        }

        if ($limit !== null) {
            $query->limit($limit);
        }

        return $query->get()->all();
    }

    /**
     * THE THREE FOLDING RULES, held here for the same reason the merchant twin holds its own copy
     * in one place: `channels()` and the cross-tab must not name the same visit differently.
     *
     * THEY ARE NOT SHARED WITH THE MERCHANT CLASS, and that is a deliberate boundary rather than
     * an oversight. `MerchantAnalyticsFigures` is Phase 05's merchant surface and this is the
     * operator's; a cross-call would make one screen's refactor the other's regression. What
     * prevents the two copies from drifting is not the sharing -- it is
     * `PlatformCrossTenantBreakdownTest::test_a_single_store_platform_folds_referers_exactly_as_the_merchant_screen_does`,
     * which drives BOTH producers over the same awkward referers on a one-store platform and
     * compares the labels. A behavioural assertion catches a divergence a shared helper would only
     * have made impossible in one direction, and it keeps working if either side is rewritten.
     */
    private static function deviceKey(mixed $raw): string
    {
        return trim((string) ($raw ?? ''));
    }

    private static function deviceLabel(string $key): string
    {
        return $key === '' ? __('Device not recorded') : $key;
    }

    /** `''` for no referer, `'?'` for one that is not a URL, else the lower-cased host. */
    private static function refererHostKey(mixed $raw): string
    {
        $referer = trim((string) ($raw ?? ''));

        if ($referer === '') {
            return '';
        }

        $host = parse_url($referer, PHP_URL_HOST);

        // An unparseable referer is not a host and must not be printed as one.
        return is_string($host) && $host !== '' ? strtolower($host) : '?';
    }

    private static function refererHostLabel(string $key): string
    {
        return match ($key) {
            '' => __('No referring page recorded'),
            '?' => __('Referring page could not be read'),
            default => $key,
        };
    }

    /**
     * REFERRING PAGES, ACROSS TENANTS -- `P05-14` / `GAP-162`, released by `D-N41`.
     *
     * ONE RANKING FOR THE WHOLE PLATFORM. The read groups by `referer` alone and never by store,
     * so the list is the platform's own biggest referrers rather than an assembly of per-store
     * lists -- see the cap constants above for why that is the decision and why the remainder is a
     * row rather than a sentence.
     *
     * THE FOLD IS IN PHP AND HAS TO BE. SQL groups NULL and the empty string apart, and the host
     * is reduced from a full URL, which SQLite cannot do at all -- so two distinct URLs on one host
     * are one row here exactly as they are on the merchant screen.
     *
     * ONE ORDERER. The buckets are formed AFTER the read, and two absences can merge into a bucket
     * larger than the named one, so the engine's `order by total` cannot decide the ranking it
     * returns -- `arsort()` does. The merchant twin records why there must not be two: with both,
     * reverting either leaves the other producing the right answer and neither mutation can be
     * caught.
     *
     * NO HOST IS FILED UNDER A MARKETING CHANNEL, the same refusal as the merchant screen: that
     * would need a maintained list of search and social domains, and a visit filed under the wrong
     * channel is worse than one shown under its own domain.
     *
     * @param  list<int>  $storeIds
     * @param  int  $visits  the window's page-view count, read ONCE in `forPlatform()` so this
     *                       table's remainder row and the Page views tile cannot disagree
     * @return array{rows: list<array{label: string, count: string}>, period: string, hint: string}
     */
    private static function channels(array $storeIds, CarbonImmutable $now, int $visits): array
    {
        if ($storeIds === []) {
            return [
                'rows' => [],
                'period' => __('not yet available'),
                'hint' => __('No store exists yet, so there is nothing to count.'),
            ];
        }

        [$from, $to] = self::recentBounds($now);

        /*
         * MAX + 1, SO "EXACTLY FULL" IS DISTINGUISHABLE FROM "MORE THAN FITS". Reading MAX and
         * testing `>= MAX` told a reader with precisely 500 distinct referring pages that the list
         * was truncated when it was not, which trains them to ignore the sentence.
         */
        $raw = self::groupedVisits($storeIds, $from, $to, 'referer', self::MAX_REFERER_ROWS + 1);
        $capped = count($raw) > self::MAX_REFERER_ROWS;

        if ($capped) {
            $raw = array_slice($raw, 0, self::MAX_REFERER_ROWS);
        }

        $hosts = [];

        foreach ($raw as $row) {
            $key = self::refererHostKey($row->bucket ?? null);

            $hosts[$key] = ($hosts[$key] ?? 0) + (int) $row->total;
        }

        arsort($hosts);

        $rows = [];

        foreach ($hosts as $host => $count) {
            $rows[] = [
                'label' => self::refererHostLabel((string) $host),
                'count' => self::ltr(number_format($count)),
            ];
        }

        $remainder = $capped ? max(0, $visits - array_sum($hosts)) : 0;

        if ($remainder > 0) {
            $rows[] = [
                'label' => __('All other referring pages'),
                'count' => self::ltr(number_format($remainder)),
            ];
        }

        $notes = [];

        if ($rows === []) {
            $notes[] = __('No visits were recorded in this period, so there is no referrer breakdown. Nothing is estimated.');
        } else {
            $notes[] = self::visitsMeaning();
            $notes[] = __('Each line is the host the visitor\'s browser named, counted across every store. No host is filed under a marketing channel: that would need a maintained list of search and social domains, and a visit filed under the wrong channel is worse than one shown under its own domain. A store\'s own domain appears here when a shopper moved between its pages.');
            $notes[] = __('A visit with no referring page is shown as not recorded, NOT as direct: a privacy setting, an in-app browser, a bookmark or an HTTPS-to-HTTP hop all remove it.');
            $notes[] = __('This is ONE ranking across every store and not a ranking per store, so a store that supplies many of the platform\'s referring pages can fill the list.');
        }

        if ($remainder > 0) {
            $notes[] = __('Only the :count most common referring pages were read individually; everything below that is carried in the "All other referring pages" row, so the column still adds up to the page views for this period.', [
                'count' => self::ltr(number_format(self::MAX_REFERER_ROWS)),
            ]);
        } elseif ($capped) {
            $notes[] = __('Only the :count most common referring pages were read, so a rarely used referring page may not be represented in any row.', [
                'count' => self::ltr(number_format(self::MAX_REFERER_ROWS)),
            ]);
        }

        return [
            'rows' => $rows,
            'period' => self::recentPeriod(),
            'hint' => implode(' ', $notes),
        ];
    }

    /**
     * DEVICE *BY* REFERRING PAGE, ACROSS TENANTS -- `P05-14`, released by `D-N41`.
     *
     * THE CROSS-TAB OF THE TWO BREAKDOWNS BESIDE IT, and it is blocked by -- and released by --
     * exactly the same decision as `channels`, not by analogy: one of its two axes IS `channels`'
     * axis. Pairing it with the device axis makes the bucket count larger and never smaller, so it
     * could not have been buildable while `channels` was not.
     *
     * THE COMPOSITE LABEL IS BUILT HERE AND NOWHERE ELSE, so the screen and the file cannot
     * disagree about what a pair is called. The two parts also travel separately, because the
     * export writes them as their own columns.
     *
     * @param  list<int>  $storeIds
     * @return array{rows: list<array{label: string, device: string, channel: string, count: string}>, period: string, hint: string}
     */
    private static function deviceChannels(array $storeIds, CarbonImmutable $now, int $visits): array
    {
        if ($storeIds === []) {
            return [
                'rows' => [],
                'period' => __('not yet available'),
                'hint' => __('No store exists yet, so there is nothing to count.'),
            ];
        }

        [$from, $to] = self::recentBounds($now);

        $raw = self::groupedVisits($storeIds, $from, $to, ['device', 'referer'], self::MAX_DEVICE_CHANNEL_ROWS + 1);
        $capped = count($raw) > self::MAX_DEVICE_CHANNEL_ROWS;

        if ($capped) {
            $raw = array_slice($raw, 0, self::MAX_DEVICE_CHANNEL_ROWS);
        }

        /*
         * FOLDED IN PHP, which is not optional: SQL groups NULL and the empty string apart on BOTH
         * columns, so one absence can arrive as up to four rows.
         */
        $pairs = [];

        foreach ($raw as $row) {
            $key = self::deviceKey($row->bucket0 ?? null)."\x00".self::refererHostKey($row->bucket1 ?? null);

            $pairs[$key] = ($pairs[$key] ?? 0) + (int) $row->total;
        }

        arsort($pairs);

        $rows = [];

        foreach ($pairs as $key => $count) {
            [$deviceKey, $hostKey] = explode("\x00", (string) $key, 2);

            $rows[] = [
                'label' => self::deviceLabel($deviceKey).' — '.self::refererHostLabel($hostKey),
                'device' => self::deviceLabel($deviceKey),
                'channel' => self::refererHostLabel($hostKey),
                'count' => self::ltr(number_format($count)),
            ];
        }

        $remainder = $capped ? max(0, $visits - array_sum($pairs)) : 0;

        if ($remainder > 0) {
            $rows[] = [
                'label' => __('All other pairs'),
                'device' => __('All other pairs'),
                'channel' => __('All other pairs'),
                'count' => self::ltr(number_format($remainder)),
            ];
        }

        if ($rows === []) {
            return [
                'rows' => [],
                'period' => self::recentPeriod(),
                'hint' => __('No visits were recorded in this period, so there is no breakdown by device and referring page. Nothing is estimated.'),
            ];
        }

        $notes = [
            self::visitsMeaning(),
            __('Each row is one device paired with one referring page, so a device appears once per referring page it arrived from.'),
            __('There is no link in this product between a page view and an order, so no row here can be turned into a conversion rate.'),
            __('This is ONE ranking across every store and not a ranking per store, so a store that supplies many of the platform\'s referring pages can fill the list.'),
        ];

        if ($remainder > 0) {
            $notes[] = __('Only the :count most common device and referring-page pairs were read individually; everything below that is carried in the "All other pairs" row, so the column still adds up to the page views for this period.', [
                'count' => self::ltr(number_format(self::MAX_DEVICE_CHANNEL_ROWS)),
            ]);
        } elseif ($capped) {
            $notes[] = __('Only the :count most common device and referring-page pairs were read, so a rare pair may not be represented in any row.', [
                'count' => self::ltr(number_format(self::MAX_DEVICE_CHANNEL_ROWS)),
            ]);
        }

        return [
            'rows' => $rows,
            'period' => self::recentPeriod(),
            'hint' => implode(' ', $notes),
        ];
    }

    /**
     * CAMPAIGN TRAFFIC, ACROSS TENANTS -- `P05-14`, released by `D-N42`.
     *
     * `D-N42` asked whether the operator's campaign traffic should be AGGREGATED by label across
     * tenants -- one row per label, which silently merges unrelated campaigns that happen to share
     * a name -- or ATTRIBUTED per store, one row per (store, label), which is honest and is a
     * different figure from the merchant tile. Its third option was to aggregate AND show the store
     * count beside each label.
     *
     * **DECIDED 2026-12-06, under this session's authority to decide a product default rather than
     * leave an approved requirement unbuilt: the third.** One row per label keeps the figure the
     * same shape and the same name as the merchant tile, which is what *"the same metrics across
     * tenants"* asks for. The hazard in plain aggregation is real and is exactly the one `D-N42`
     * names -- `spring` in nine stores is nine campaigns and one row -- so the number of stores is
     * printed beside the row and the merge becomes visible instead of hidden. Per-store attribution
     * is refused for this panel because it multiplies the rows by tenants and turns a platform
     * figure into a per-store table that the row cap then truncates by store rather than by
     * traffic.
     *
     * SO THE READ GROUPS BY `store_id` AND `url`, and the store axis exists ONLY to count the
     * distinct stores behind each label. No store is named, which matters: a campaign tag is
     * visitor-authored text, and pairing it with a named tenant on a shared screen would publish a
     * merchant's campaign vocabulary beside their identity for no reporting gain.
     *
     * THREE CLAIMS THIS REFUSES, inherited whole from the merchant twin because they are properties
     * of the data and not of the scope: no attribution and no campaign revenue (nothing links a
     * visit row to an order row -- `D-N33`); it counts LANDINGS and not people or sessions; and
     * last-touch is not assumed, only the request that actually carried the tag is counted.
     *
     * NO REMAINDER ROW HERE, unlike the two breakdowns above. They partition every page view in the
     * window, so what the cap leaves out is computable from the window's own total. This panel
     * counts only the views that arrived carrying a tag, and how many tagged views lie beyond the
     * cap cannot be known without reading past it -- so the cap is stated in words and no number is
     * invented for it.
     *
     * @param  list<int>  $storeIds
     * @return array{rows: list<array{label: string, stores: string, detail: string, count: string}>, period: string, hint: string}
     */
    private static function campaigns(array $storeIds, CarbonImmutable $now): array
    {
        if ($storeIds === []) {
            return [
                'rows' => [],
                'period' => __('not yet available'),
                'hint' => __('No store exists yet, so there is nothing to count.'),
            ];
        }

        [$from, $to] = self::recentBounds($now);

        /*
         * THE PRE-FILTER IS A SUPERSET, DELIBERATELY. `LIKE '%utm%'` narrows the read cheaply and
         * decides nothing: what counts as a tag is settled by parsing the query string, so
         * `/products/autumn-outmoded-hat` is read and then dropped. A tighter SQL pattern would
         * have to reason about LIKE's own `_` wildcard and could silently MISS campaign traffic,
         * which is the worse failure of the two. Without it the cap would be spent on untagged
         * storefront URLs and campaign traffic would be dropped systematically.
         */
        $raw = self::groupedVisits(
            $storeIds,
            $from,
            $to,
            ['store_id', 'url'],
            self::MAX_CAMPAIGN_URL_ROWS + 1,
            '%utm%',
            'url',
        );

        $capped = count($raw) > self::MAX_CAMPAIGN_URL_ROWS;

        if ($capped) {
            $raw = array_slice($raw, 0, self::MAX_CAMPAIGN_URL_ROWS);
        }

        $buckets = [];
        $storesPerLabel = [];

        foreach ($raw as $row) {
            $tags = self::campaignTags((string) ($row->bucket1 ?? ''));

            if ($tags === null) {
                continue;
            }

            [$source, $campaign] = $tags;

            // A campaign name and a source are different questions and both are shown; a
            // half-tagged link keeps its own row, because half-tagged links are what people paste.
            $label = $campaign === '' ? $source : $campaign.' — '.$source;

            $buckets[$label] = ($buckets[$label] ?? 0) + (int) $row->total;
            $storesPerLabel[$label][(int) ($row->bucket0 ?? 0)] = true;
        }

        arsort($buckets);

        $rows = [];

        foreach ($buckets as $label => $count) {
            $rows[] = [
                /*
                 * THE LABEL IS ISOLATED BECAUSE A VISITOR WROTE IT. Blade's `{{ }}` escapes the
                 * HTML, so this is not an injection -- what `e()` does NOT neutralise is a Unicode
                 * BIDI OVERRIDE, which is not markup and survives escaping intact: a tag carrying
                 * one reorders the glyphs of whatever follows it, including the rows after it.
                 * `ltr()` wraps the value in an ISOLATE, so the worst a crafted tag can do is
                 * scramble its own cell. It is also the ordinary bilingual fix.
                 */
                'label' => self::ltr((string) $label),
                'stores' => self::ltr(number_format(count($storesPerLabel[$label] ?? []))),
                /*
                 * THE SAME TWO VALUES THE SCREEN'S THIRD COLUMN SHOWS, COMPOSED ONCE, FOR THE FILE.
                 * `FigureCsv::breakdownRows()` writes a label and a count; the store count is the
                 * `D-N42` disclosure that makes a merged label visible, so a download without it
                 * would carry a number belonging to no single campaign. It is composed here rather
                 * than in the handler so the file and the panel cannot name the same row
                 * differently -- the omission this screen's export has already made three times.
                 */
                'detail' => __('used by :count store(s)', [
                    'count' => number_format(count($storesPerLabel[$label] ?? [])),
                ]),
                'count' => self::ltr(number_format($count)),
            ];
        }

        $notes = [];

        if ($rows === []) {
            $notes[] = __('No visit in this period arrived on a link carrying campaign tags, so there is nothing to break down. Nothing is estimated.');
        } else {
            $notes[] = __('Each line counts landings: requests that arrived carrying campaign tags. It is not a count of people or of sessions, and a visitor who arrives on a tagged link and then browses further adds one line here and several page views to the figure above, so the two are not comparable.');
            $notes[] = __('No order is linked to a campaign anywhere in the data, so this cannot say what a campaign earned and no revenue figure is offered. It reports arrivals only.');
            $notes[] = __('A link tagged with a source but no campaign name is shown under its source alone.');
            $notes[] = __('Campaign tags are written by whoever shared the link, and the same tag can be used by several stores for unrelated campaigns. Each line adds up every store that used the tag, and the Stores column says how many that is, so a line whose Stores figure is above one is not one campaign.');
        }

        if ($capped) {
            $notes[] = __('Only the :count most common tagged landing addresses were read, so a rarely used tagged link may not be represented in any row.', [
                'count' => self::ltr(number_format(self::MAX_CAMPAIGN_URL_ROWS)),
            ]);
        }

        return ['rows' => $rows, 'period' => self::recentPeriod(), 'hint' => implode(' ', $notes)];
    }

    /**
     * The `[source, campaign]` a URL carries, or NULL when it carries no usable tag.
     *
     * A campaign with no SOURCE returns null: `utm_campaign=spring` alone names a campaign but not
     * where it ran, and a row labelled only `spring` would sit beside rows labelled
     * `spring — newsletter` and read as a third channel.
     *
     * @return array{0: string, 1: string}|null
     */
    private static function campaignTags(string $url): ?array
    {
        $query = parse_url($url, PHP_URL_QUERY);

        if (! is_string($query) || $query === '') {
            return null;
        }

        parse_str($query, $parameters);

        $values = [];

        foreach (['utm_source', 'utm_campaign'] as $tag) {
            $raw = $parameters[$tag] ?? '';
            // An array-shaped parameter (`utm_source[]=x`) is not a tag; `trim` would fatal on it.
            $values[$tag] = is_string($raw) ? trim($raw) : '';
        }

        if ($values['utm_source'] === '') {
            return null;
        }

        return [$values['utm_source'], $values['utm_campaign']];
    }

    /**
     * CONVERSION, ACROSS TENANTS -- `P05-14`, and the one figure on this screen whose BASIS is a
     * question somebody else has to answer.
     *
     * `D-N32` is open on what a conversion rate should divide BY. The requirement expects visitors
     * or sessions; the storefront records one row per request, no visit is linked to the order it
     * led to, and WITHDRAWING the tile is one of that decision's three registered options. The
     * previous reading of `P05-14` therefore left this counterpart unbuilt, so that the contested
     * basis would not reach a second screen.
     *
     * **BUILT ON 2026-12-06, AND NOTHING ABOUT THE BASIS IS DECIDED HERE.** The basis is already
     * shipped: `MerchantAnalyticsFigures::conversion()` has divided orders by page views on the
     * merchant screen since P5-4b, with its disclosure, and `PHASE-05-METRIC-DEFINITIONS.md` §13 is
     * where that definition lives and where `D-N32` is recorded. The requirement is *"the same
     * metrics across tenants"*; showing the operator the same quantity under the same name invents
     * no definition, and a withdrawal under `D-N32`(c) removes this tile with its twin rather than
     * leaving one behind. What engineering may not do is redefine the figure, and this does not.
     *
     * ONE THING IS GENUINELY HARDER ACROSS TENANTS, AND IT IS NOT THE BASIS. Page views are
     * attributed per store and a store that has never logged one contributes NO denominator -- so
     * dividing every store's orders by only some stores' page views would overstate the platform's
     * rate by an unbounded amount, for a reason that has nothing to do with `D-N32`. **So the
     * numerator is restricted to the stores that have logged a page view, and the stores left out
     * are COUNTED AND DISCLOSED** -- the same choice `payments()` makes for a store the ledger
     * cannot vouch for, and the reason this method takes the attribution read rather than the plain
     * order count. The denominator needs no restriction: a store with no visit row anywhere has
     * none inside the window either, so the window's page-view total already belongs to exactly
     * the included stores.
     *
     * NO VISITS MEANS NO RATIO, not zero per cent: dividing by nothing is undefined, and a platform
     * whose visit log is empty would otherwise be told its conversion is 0%, which reads as a
     * failure rather than as no data.
     *
     * NO BASELINE AND NO TREND. The merchant tile compares against the previous equally long window
     * and suppresses the comparison when that window reaches back past page-view coverage. Across
     * tenants the suppression test would have to hold for every store at once, and a platform trend
     * computed from a denominator whose store set changed between the two windows would report a
     * movement in coverage as a movement in conversion. That is the figure this method refuses to
     * print, so no comparison is offered at all.
     *
     * @param  list<int>  $storeIds
     * @param  array{visits: int, storeIds: list<int>, latestStart: ?CarbonImmutable, withoutAnyView: int}  $attribution
     */
    private static function conversion(array $storeIds, CarbonImmutable $now, array $attribution): CaveatedFigure
    {
        if ($storeIds === []) {
            return self::nothingYet(__('No store exists yet, so there is nothing to divide.'));
        }

        [$from, $to] = self::recentBounds($now);

        $meaning = [
            __('Orders divided by storefront page views in this period, across the stores whose page views are recorded.'),
            self::visitsMeaning(),
            __('The same basis as the merchant screen\'s own conversion figure: one page view per request, and every order the store took, including orders entered by hand and taken at a point of sale. No page view is linked to the order it led to anywhere in this product, so this is not a funnel.'),
        ];

        if ($attribution['withoutAnyView'] > 0) {
            $meaning[] = __('Stores left out of both halves of this rate because they have never logged a page view: :count. Counting their orders against other stores\' page views would raise the rate for a reason that has nothing to do with selling.', [
                'count' => self::ltr(number_format($attribution['withoutAnyView'])),
            ]);
        }

        if ($attribution['latestStart'] !== null && $attribution['latestStart']->startOfDay()->greaterThan($from->startOfDay())) {
            $meaning[] = __('Page views are attributed to individual stores only from :date, the latest start among the stores that have logged one, so the lower half of this rate covers only part of the period.', [
                'date' => self::ltr($attribution['latestStart']->locale(app()->getLocale())->isoFormat('D MMM YYYY')),
            ]);
        }

        if ($attribution['visits'] <= 0) {
            return CaveatedFigure::of(null, self::recentPeriod(), [], array_merge($meaning, [
                __('No page views were recorded in this period, so there is nothing to divide by.'),
            ]));
        }

        $orders = $attribution['storeIds'] === [] ? 0 : (int) \App\Models\Order::query()
            ->whereIn('store_id', $attribution['storeIds'])
            ->whereBetween('order_date', [$from, $to])
            ->toBase()
            ->count();

        $rate = ($orders / $attribution['visits']) * 100;

        if ($orders > $attribution['visits']) {
            $meaning[] = __('There are more orders than recorded page views, so some orders arrived by a route that logs no page view.');
        }

        /* A RATIO OF TWO COUNTS, so no money caveat applies; what limits it -- the stores left out
           and when attribution began -- is stated above and neither is a `MetricCaveat` key,
           because the vocabulary has none for page-view coverage. */
        return CaveatedFigure::of(
            // Two decimals, because a real storefront rate is commonly under 5% and whole numbers
            // hide it. The merchant tile's own precision, so the two cannot read differently.
            self::ltr(number_format($rate, 2).'%'),
            self::recentPeriod(),
            [],
            $meaning,
        );
    }

    /**
     * COUPON DISCOUNTS GIVEN, ACROSS TENANTS -- `P05-14`, and the blocker it was declared under is
     * REFUTED.
     *
     * **THE DECLARED GATE WAS THE WRONG FACT.** `P05-14`'s Gap and
     * `MerchantAndPlatformFigureParityTest` both recorded this figure as blocked because
     * `order_coupon_details` carries no `store_id`, so a redemption could not be attributed to a
     * store. The column really is absent -- measured, and still asserted as a premise. It is not
     * the gate: `CouponRedemption::for()` has never queried that table directly. It joins from
     * `orders`, takes its tenant predicate from the order, and its own docblock says exactly that;
     * `windowIsFullyRecorded()` already has a cross-tenant branch which decides coverage PER STORE
     * and ANDs the answers, written for this case. So attribution across tenants was built before
     * the gate was written, and nothing here adds a query.
     *
     * WHAT IS TRUE, and is the reason the figure is usually withheld rather than shown: the window
     * is authoritative only if EVERY included store's redemption records are complete for it. One
     * store still carrying pre-fix history (P4-F134 under-counted, P4-F135 over-counted, and
     * history is deliberately not backfilled by owner decision D1) makes the summed figure carry
     * those errors too -- so across many tenants the honest answer will often be "we cannot say",
     * with the reason. That state is not a failure of this panel; it is the one the merchant tile
     * has shipped since P5-5, and a merchant shown a figure beside a sentence saying it cannot be
     * trusted reads the figure.
     *
     * PER CURRENCY AND NEVER SUMMED, which is why this is a rows block where the merchant twin is a
     * tile. Decision 1 of this class: a cross-tenant money figure is a SET of per-currency amounts.
     * `total()` is not called -- on a multi-currency platform it throws by design, and the answer
     * it would give does not exist for want of a historical exchange rate.
     *
     * THE SCOPE IS EVERY STORE AND NOT THE LEDGER'S INCLUDED SET. A coupon redemption is recorded
     * on `order_coupon_details`, not on `store_order_financials`, so `LedgerCoverage` says nothing
     * about whether a redemption was logged -- excluding a store for want of a financial row would
     * drop coupons for a reason that has nothing to do with coupons. Coverage here is
     * `CouponRedemptionCoverage`'s, inside the metric.
     *
     * THE CAVEAT SENTENCES ARE THE METRIC'S OWN, WHOLE. `FLOAT_PRECISION` is unconditional --
     * `order_coupon_details.coupon_discount_amount` is a FLOAT -- and one of the two coupon caveats
     * always applies. A rows block has no carrier to derive its words from, so they are appended
     * from `caveatMessages()` rather than restated here: a hand-written subset is the per-view
     * omission `CaveatedFigure` exists to prevent, wearing a different hat.
     *
     * @param  list<int>  $storeIds
     * @return array{rows: list<array{currency: string, amount: string}>, period: string, hint: string}
     */
    private static function redemptions(array $storeIds, CarbonImmutable $now): array
    {
        if ($storeIds === []) {
            return [
                'rows' => [],
                'period' => __('not yet available'),
                'hint' => __('No store exists yet, so there is nothing to total. Nothing is reconstructed.'),
            ];
        }

        $result = (new CouponRedemption())->for(
            MetricScope::stores($storeIds),
            self::recentWindow($now),
        );

        if (! $result->isAuthoritative()) {
            /*
             * WITHHELD, WITH THE REASON AND WITH THE COUNT OF STORES BEHIND IT. "Not authoritative"
             * is one verdict over every store, and an operator cannot act on it without knowing
             * whether it is one tenant's history or all of them -- so the stores whose records
             * cannot vouch for this window are counted here. The count is read from
             * `CouponRedemptionCoverage`, the same source the metric's own verdict comes from, so
             * the sentence and the verdict cannot disagree.
             */
            $incomplete = 0;

            foreach ($storeIds as $storeId) {
                $coverage = CouponRedemptionCoverage::forStore((int) $storeId);

                $completeFrom = $coverage->completeFrom();

                if (! $coverage->isComplete()
                    && ($completeFrom === null || $completeFrom->greaterThan(self::recentBounds($now)[0]))) {
                    $incomplete++;
                }
            }

            $notes = [__('Coupon redemptions are recorded in full only for part of this period in at least one store, so no cross-store total is shown. Earlier redemptions are not reconstructed, and a total that mixed a complete store with an incomplete one would carry the incomplete store\'s errors without saying so.')];

            if ($incomplete > 0) {
                $notes[] = __('Stores whose coupon records cannot vouch for the whole of this period: :count.', [
                    'count' => self::ltr(number_format($incomplete)),
                ]);
            }

            return [
                'rows' => [],
                'period' => self::recentPeriod(),
                'hint' => implode(' ', array_merge($notes, $result->caveatMessages())),
            ];
        }

        $byCurrency = $result->byCurrency();

        // Deterministic order, for the reason `payments()` and `profit()` record: `GROUP BY`
        // guarantees none.
        ksort($byCurrency);

        $rows = [];

        foreach ($byCurrency as $currency => $amount) {
            $rows[] = [
                'currency' => MoneyText::currencyLabel((string) $currency),
                'amount' => self::ltr(number_format($amount, 2)),
            ];
        }

        $notes = [__('What coupons cost every store in this period, read from the coupon records attached to each order. Each currency is shown on its own line and the lines are NOT added together: converting them would need the exchange rate on each order\'s own date, and no such record exists.')];

        if (array_key_exists(MetricResult::UNKNOWN_CURRENCY, $byCurrency)) {
            $notes[] = self::unknownCurrencyRowNote();
        }

        return [
            'rows' => $rows,
            'period' => self::recentPeriod(),
            'hint' => implode(' ', array_merge($notes, $result->caveatMessages())),
        ];
    }

    /**
     * THE ONE SENTENCE EVERY VISIT-DERIVED FIGURE ON THIS SCREEN CARRIES.
     *
     * Extracted from `visits()` when `channels`, `deviceChannels` and `conversion` arrived and
     * needed the same words: four surfaces quoting one sentence is one translation and one claim,
     * and four copies of it is how a screen comes to describe the same count two ways.
     */
    private static function visitsMeaning(): string
    {
        return __('Page views of every store\'s storefront, counted once per request. It is not a count of people: the same visitor browsing five pages is five, and automated traffic such as search-engine crawlers and link previews is included.');
    }

    /**
     * WHEN PAGE-VIEW ATTRIBUTION BEGAN, WHICH STORES HAVE NEVER LOGGED ONE, AND HOW MANY VIEWS THE
     * WINDOW HOLDS -- read ONCE for the whole screen.
     *
     * Three figures now depend on these: the Page views tile, the two breakdowns whose remainder
     * row is the window's total minus what their rows hold, and the conversion rate whose
     * numerator is restricted to the attributed stores. Reading them per figure would let the
     * remainder row disagree with the tile above it, which is the defect this screen exists to
     * avoid rather than one it may introduce.
     *
     * TWO AGGREGATE STATEMENTS, NO ROW LOADED. The grouped scan returns at most one row per store.
     * It is computed over ALL TIME and not over the window, because the question is when recording
     * started, not what happened lately.
     *
     * @param  list<int>  $storeIds
     * @return array{visits: int, storeIds: list<int>, latestStart: ?CarbonImmutable, withoutAnyView: int}
     */
    private static function visitAttribution(array $storeIds, CarbonImmutable $now): array
    {
        if ($storeIds === []) {
            return ['visits' => 0, 'storeIds' => [], 'latestStart' => null, 'withoutAnyView' => 0];
        }

        [$from, $to] = self::recentBounds($now);

        $visits = (int) Visit::query()
            ->whereIn('store_id', $storeIds)
            ->whereBetween('created_at', [$from, $to])
            ->toBase()
            ->count();

        $starts = Visit::query()
            ->whereIn('store_id', $storeIds)
            ->selectRaw('store_id, MIN(created_at) as first_seen')
            ->groupBy('store_id')
            ->toBase()
            ->get();

        $latestStart = null;
        $attributed = [];

        foreach ($starts as $row) {
            $attributed[] = (int) ($row->store_id ?? 0);

            if (($raw = $row->first_seen ?? null) === null) {
                continue;
            }

            $seen = CarbonImmutable::parse($raw);

            if ($latestStart === null || $seen->greaterThan($latestStart)) {
                $latestStart = $seen;
            }
        }

        return [
            'visits' => $visits,
            'storeIds' => $attributed,
            'latestStart' => $latestStart,
            'withoutAnyView' => count($storeIds) - $starts->count(),
        ];
    }

    private static function recentWindow(CarbonImmutable $now): MetricWindow
    {
        [$from, $to] = self::recentBounds($now);

        return MetricWindow::between($from, $to);
    }

    /**
     * THE TWO BOUNDS, extracted so this screen has ONE definition of "the last 30 days".
     *
     * `recentWindow()` wraps them for the metric layer; the device breakdown needs them raw,
     * because it reads `Visit` directly as `topStoresByPageViews()` does rather than through a
     * metric. Going back through `MetricWindow::from()`/`to()` for that would mean handling two
     * nullable returns that this construction can never produce -- `MetricWindow` is nullable
     * because `allTime()` and `since()` exist, not because `between()` can yield one -- and a
     * `whereBetween` handed a null silently matches nothing. One source, no nullable, and the
     * breakdown cannot drift from the tiles beside it.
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

    /** The merchant screen's EXISTING key, not a second one saying the same thing in other words. */
    private static function recentPeriod(): string
    {
        return __('last :count days', ['count' => number_format(self::RECENT_DAYS)]);
    }

    /**
     * GAP-152 / P05-04 — a carrier, like every other single figure on this screen.
     *
     * No metric ran, so there are no caveats to carry: only the reason there is no figure, which is
     * itself the whole disclosure. `FinanceLedgerFigures::tile()` says the same of its own
     * no-window branch, in those words.
     */
    private static function nothingYet(string $why): CaveatedFigure
    {
        return CaveatedFigure::of(null, __('not yet available'), [], [$why]);
    }

    /**
     * Bidi isolation, as MerchantAnalyticsFigures does: a Western-digit number inside an Arabic
     * sentence otherwise reorders around neighbouring punctuation.
     */
    /**
     * `P05-10` / `P5-5` — WHICH COUPONS DISCOUNTED MONEY ACROSS EVERY STORE.
     *
     * THE MERCHANT'S PANEL WITH ONE ADDITION AND ONE SUBTRACTION, both forced by the wider scope.
     *
     *   * ADDED: how many STORES are behind a row. `coupons` is per store, so two tenants can each
     *     own a coupon spelled `SPRING`, and a grouped row MERGES them -- an operator reading
     *     "SPRING: 900.00" over a platform where nine stores ran their own SPRING would take it for
     *     one campaign. `D-N42` settled the identical question for campaign traffic and the answer
     *     there is to say how many stores the row covers; `CouponPerformanceRows` appends it from
     *     the count `byCoupon()` computes, so the screen and the download cannot differ.
     *   * SUBTRACTED: nothing is converted and nothing is totalled. A row whose stores sell in two
     *     currencies lists both amounts in its own cell, separated, never summed -- §11 rule 3, and
     *     there is no historical rate to convert with.
     *
     * THE SCOPE IS EVERY STORE OVER THE RECENT WINDOW, exactly as `redemptions()` above, and for
     * `redemptions()`' own reason: this reads the coupon records attached to orders, so
     * `LedgerCoverage` has nothing to say about it and excluding a store for want of a FINANCIAL row
     * would drop its coupons for a reason that has nothing to do with coupons.
     *
     * THE WITHHELD BRANCH IS `redemptions()`' BRANCH, REUSED RATHER THAN RESTATED. It already counts
     * the stores whose records cannot vouch for the window, from the same `CouponRedemptionCoverage`
     * the verdict comes from, so the sentence and the verdict cannot disagree. One store still
     * carrying pre-fix history is enough to withhold, which is the common state across many tenants
     * and is not an error.
     *
     * @param  list<int>  $storeIds
     * @return array{rows: list<array{label: string, detail: string, count: string}>, period: string, hint: string}
     */
    private static function couponPerformanceAcrossStores(array $storeIds, CarbonImmutable $now): array
    {
        if ($storeIds === []) {
            return self::noStoreBlock();
        }

        $metric = new CouponRedemption();
        $scope = MetricScope::stores($storeIds);
        $window = self::recentWindow($now);

        $total = $metric->for($scope, $window);

        if (! $total->isAuthoritative()) {
            /* The SAME withheld block the total above it shows, down to the store count: a panel
               that said "we cannot say" for a different reason than the figure it breaks down would
               be two verdicts on one record. */
            return self::redemptions($storeIds, $now);
        }

        $built = CouponPerformanceRows::build($metric->byCoupon($scope, $window), true);

        $notes = [
            __('How much each coupon actually took off across every store, read from the discount recorded against each order. The rows add up to the coupon total above. A coupon code used by more than one store says so on its own row, because two stores can use the same code for different campaigns.'),
        ];

        return [
            'rows' => $built['rows'],
            'period' => self::recentPeriod(),
            'hint' => implode(' ', array_merge(
                $notes,
                array_map(
                    static fn (string $caveat): string => MetricCaveat::message($caveat),
                    $built['caveats'] === [] ? $total->caveats() : $built['caveats']
                )
            )),
        ];
    }

    /**
     * `D-N35` / `P05-14` — §3 ACROSS TENANTS: WHAT IS STILL OWED, SPLIT BY WHY, PER CURRENCY.
     *
     * THREE ROWS PER CURRENCY, NEVER ONE NUMBER. {@see UnpaidOrders}'s own docblock — *"Collapsing
     * them is how a COD book looks like bad debt"* — is a statement about a merchant's receivables
     * and is MORE true across tenants, not less: a platform-wide figure that merged cash a courier
     * is carrying with orders nobody has paid for would be the same misreading at scale.
     *
     * THE LEDGER'S INCLUDED SET, because this reads the same record `payments` does
     * (`store_order_financials`). A store whose financial record cannot vouch for any period is
     * excluded and counted in the disclosure, exactly as there.
     *
     * @param  array{included: list<int>, excluded: list<int>, verifiedFrom: ?CarbonImmutable, allComplete: bool, undatedWithoutRow: int}  $coverage
     * @return array{rows: list<array{label: string, detail: string, count: string}>, period: string, hint: string}
     */
    private static function unpaidOrdersAcrossStores(array $coverage): array
    {
        $labels = [
            UnpaidOrders::AWAITING_COD_COLLECTION => __('Cash on delivery still to collect'),
            UnpaidOrders::AWAITING_MANUAL_SETTLEMENT => __('Bank transfers awaiting settlement'),
            UnpaidOrders::GENUINELY_UNPAID => __('Unpaid'),
        ];

        return self::entitlementBreakdownAcrossStores(
            $coverage,
            static fn (MetricScope $scope, MetricWindow $window): array => (new UnpaidOrders())->all($scope, $window),
            $labels,
            __('What orders across every store still owe, read from each order\'s financial record and split by WHY it is outstanding. The three parts are never added together, and neither are two currencies. Cancelled orders are not counted at all.'),
        );
    }

    /**
     * `D-N35` / `P05-14` — §10 ACROSS TENANTS: SHIPPING AND TAX, KEPT APART.
     *
     * @param  array{included: list<int>, excluded: list<int>, verifiedFrom: ?CarbonImmutable, allComplete: bool, undatedWithoutRow: int}  $coverage
     * @return array{rows: list<array{label: string, detail: string, count: string}>, period: string, hint: string}
     */
    private static function shippingAndTaxAcrossStores(array $coverage): array
    {
        $labels = [
            /* `__('Shipping')` IS DECLARED AND MISTRANSLATED, so the obvious label would have
               printed the wrong word on the Arabic page while every ratchet read clean. Measured
               2026-12-13: `ar.json` renders the bare key as "النقل البحري" -- SEA FREIGHT -- a
               vendored artefact (`Shipping Class` is "فئة السفن", ship class, from the same hand).
               A declared key is not a correct key, and the localisation census can only see the
               first. `Shipping charged` is this project's own key for exactly this figure, on
               `reports/_sales_stats.blade.php`, and it is declared correctly in both files; the
               ratchet's own message says to reuse such a key rather than add a near duplicate, so
               this row does, and `Tax charged` is its symmetric partner. The bare `Shipping` entry
               is left for whoever owns that surface: re-wording a key 70 vendored modules print is
               not this lane's to make. */
            ShippingAndTax::SHIPPING => __('Shipping charged'),
            ShippingAndTax::TAX => __('Tax charged'),
        ];

        return self::entitlementBreakdownAcrossStores(
            $coverage,
            static fn (MetricScope $scope, MetricWindow $window): array => (new ShippingAndTax())->all($scope, $window),
            $labels,
            __('What customers were charged for delivery and for tax across every store, read from each order\'s financial record rather than from the order\'s own columns, which a refund request can change. Tax is remitted and delivery is paid to a carrier, so neither is the platform\'s to keep, and the two are never added together. Every order with a financial record is counted, whether or not it has been paid for.'),
        );
    }

    /**
     * THE SHARED SHAPE OF THE TWO MULTI-PART ENTITLEMENT BREAKDOWNS.
     *
     * One row per (part, currency), so a reader can never add two denominations and never merge
     * two parts. Written once because the two differ only in which metric they call and what they
     * say about themselves — a second copy of the loop is the hazard this screen's own
     * `unknownCurrencyRowNote()` was extracted to avoid, in its words: *"the same row, the same
     * silence, fixed in both tables at once"*.
     *
     * @param  array{included: list<int>, excluded: list<int>, verifiedFrom: ?CarbonImmutable, allComplete: bool, undatedWithoutRow: int}  $coverage
     * @param  callable(MetricScope, MetricWindow): array<string, MetricResult>  $read
     * @param  array<string, string>  $labels  sub-metric key => the row's label
     * @return array{rows: list<array{label: string, detail: string, count: string}>, period: string, hint: string}
     */
    private static function entitlementBreakdownAcrossStores(
        array $coverage,
        callable $read,
        array $labels,
        string $meaning,
    ): array {
        if ($coverage['included'] === []) {
            return [
                'rows' => [],
                'period' => __('not yet available'),
                'hint' => __('No store has a financial record this view can read, so there is nothing to total. Nothing is reconstructed.'),
            ];
        }

        $results = $read(MetricScope::stores($coverage['included']), self::coverageWindow($coverage));

        $rows = [];
        $unknownCurrency = false;
        $caveats = [];

        foreach ($labels as $subMetric => $label) {
            $result = $results[$subMetric];
            $byCurrency = $result->byCurrency();
            $caveats = array_merge($caveats, $result->caveats());

            // Deterministic order, for the reason `payments()` records: `GROUP BY` guarantees none.
            ksort($byCurrency);

            if ($byCurrency === []) {
                /* A PART WITH NOTHING OUTSTANDING STILL GETS A ROW. A part that vanished would read
                   as a part this view does not compute, which is a different claim from "nothing is
                   outstanding under this heading". `breakdownRows()` makes the same choice for an
                   empty breakdown and says so. */
                $rows[] = ['label' => $label, 'detail' => __('No amount recorded'), 'count' => self::ltr(number_format(0, 2))];

                continue;
            }

            foreach ($byCurrency as $currency => $amount) {
                if ((string) $currency === MetricResult::UNKNOWN_CURRENCY) {
                    $unknownCurrency = true;
                }

                $rows[] = [
                    'label' => $label,
                    // Through MoneyText, which holds the one definition of this label (FIN-SYM).
                    'detail' => MoneyText::currencyLabel((string) $currency),
                    'count' => self::ltr(number_format($amount, 2)),
                ];
            }
        }

        $notes = array_merge(
            [$meaning],
            $unknownCurrency ? [self::unknownCurrencyRowNote()] : [],
            self::coverageNotes($coverage),
            /* THE METRICS' OWN CAVEATS, WHOLE. A rows block has no carrier to derive its words from,
               so they are appended from the vocabulary rather than restated here -- the per-view
               omission `CaveatedFigure` exists to prevent, wearing a different hat. `redemptions()`
               records the same reason for the same move. */
            array_map(
                static fn (string $caveat): string => MetricCaveat::message($caveat),
                array_values(array_unique($caveats))
            ),
        );

        return [
            'rows' => $rows,
            'period' => self::coveragePeriod($coverage),
            'hint' => implode(' ', array_values(array_unique($notes))),
        ];
    }

    /**
     * `D-N35` / `P05-14` — §4 ACROSS TENANTS: the value of what was cancelled, per currency.
     *
     * @param  array{included: list<int>, excluded: list<int>, verifiedFrom: ?CarbonImmutable, allComplete: bool, undatedWithoutRow: int}  $coverage
     * @return array{rows: list<array{currency: string, amount: string}>, period: string, hint: string}
     */
    private static function cancellationsAcrossStores(array $coverage): array
    {
        if ($coverage['included'] === []) {
            return self::noLedgerBlock();
        }

        $result = (new CancelledOrders())->for(
            MetricScope::stores($coverage['included']),
            self::coverageWindow($coverage),
        );

        return self::currencyBlock(
            $result,
            self::coveragePeriod($coverage),
            __('What customers would have paid for the orders cancelled across every store, read from each order\'s financial record. It is not money lost: an order cancelled before payment was never collected. Each currency is shown on its own line and the lines are NOT added together.'),
            self::coverageNotes($coverage),
        );
    }

    /**
     * `D-N35` / `P05-14` — §5 ACROSS TENANTS: money that really went back, per currency.
     *
     * THE SCOPE IS EVERY STORE AND NOT THE LEDGER'S INCLUDED SET, for the reason `redemptions()`
     * states for itself: a completed refund is a row on `store_wallet_transactions`, so
     * `LedgerCoverage` says nothing about whether one was recorded, and excluding a store for want
     * of a financial row would drop refunds for a reason that has nothing to do with refunds.
     *
     * @param  list<int>  $storeIds
     * @return array{rows: list<array{currency: string, amount: string}>, period: string, hint: string}
     */
    private static function refundsPaidAcrossStores(array $storeIds, CarbonImmutable $now): array
    {
        if ($storeIds === []) {
            return self::noStoreBlock();
        }

        $result = (new CompletedRefunds())->for(MetricScope::stores($storeIds), self::recentWindow($now));

        return self::currencyBlock(
            $result,
            self::recentPeriod(),
            __('Money that actually went back to customers across every store, counted on the day it moved. A refund a merchant has agreed to but not yet paid is not counted here. Each currency is shown on its own line and the lines are NOT added together.'),
        );
    }

    /**
     * `D-N35` / `P05-14` — §6 ACROSS TENANTS: the movement record's own net, per currency.
     *
     * The scope is every store, for `refundsPaidAcrossStores()`'s reason: this is the wallet
     * movement record, not the entitlement record.
     *
     * THE CROSS-CHECK'S VERDICT TRAVELS AS A CAVEAT AND IS NOT RE-DECIDED HERE. §6 says a
     * disagreement between the two computations is a reconciliation defect rather than something to
     * average, and the metric attaches one of two qualifying caveats accordingly; across tenants the
     * `not_comparable` state is the likelier of the two, because one store that changed currency
     * mid-life is enough to make the two legs' denominations differ.
     *
     * @param  list<int>  $storeIds
     * @return array{rows: list<array{currency: string, amount: string}>, period: string, hint: string}
     */
    private static function netReceiptsAcrossStores(array $storeIds, CarbonImmutable $now): array
    {
        if ($storeIds === []) {
            return self::noStoreBlock();
        }

        $result = (new NetFinancialReceipts())->for(MetricScope::stores($storeIds), self::recentWindow($now));

        return self::currencyBlock(
            $result,
            self::recentPeriod(),
            __('Money in minus money out across every store\'s wallet for order payments and refunds, counted on the day each movement was recorded. Nothing is deducted for the cost of the goods, so it is not profit. Each currency is shown on its own line and the lines are NOT added together.'),
        );
    }

    /**
     * THE PER-CURRENCY MONEY BLOCK, built from a result rather than written out a fourth time.
     *
     * `payments()`, `profit()` and `redemptions()` each hand-roll this loop, and each one's comment
     * records the same two decisions: `ksort` because `GROUP BY` guarantees no order, and the
     * unknown-currency note when that bucket is present. The three new blocks share it instead of
     * adding a fourth, fifth and sixth copy. The existing three are deliberately NOT converted in
     * this change: each carries figure-specific notes between those two steps, and re-flowing a
     * shipped money figure to save three loops would risk a number for a tidy-up.
     *
     * @param  list<string>  $extraNotes
     * @return array{rows: list<array{currency: string, amount: string}>, period: string, hint: string}
     */
    private static function currencyBlock(
        MetricResult $result,
        string $period,
        string $meaning,
        array $extraNotes = [],
    ): array {
        $byCurrency = $result->byCurrency();

        ksort($byCurrency);

        $rows = [];

        foreach ($byCurrency as $currency => $amount) {
            $rows[] = [
                'currency' => MoneyText::currencyLabel((string) $currency),
                'amount' => self::ltr(number_format($amount, 2)),
            ];
        }

        $notes = array_merge(
            [$meaning],
            array_key_exists(MetricResult::UNKNOWN_CURRENCY, $byCurrency) ? [self::unknownCurrencyRowNote()] : [],
            $extraNotes,
            $result->caveatMessages(),
        );

        return [
            'rows' => $rows,
            'period' => $period,
            'hint' => implode(' ', array_values(array_unique($notes))),
        ];
    }

    /** The ledger-derived blocks' window: all time, or from the latest verified start. */
    private static function coverageWindow(array $coverage): MetricWindow
    {
        return $coverage['verifiedFrom'] === null
            ? MetricWindow::allTime()
            : MetricWindow::since($coverage['verifiedFrom']);
    }

    /** The same window as a person reads it — `payments()`'s own two spellings. */
    private static function coveragePeriod(array $coverage): string
    {
        return $coverage['verifiedFrom'] === null
            ? __('all time')
            : __('from :date', ['date' => $coverage['verifiedFrom']->isoFormat('D MMM YYYY')]);
    }

    /**
     * WHAT A CROSS-TENANT LEDGER FIGURE LEAVES OUT — `payments()`'s three sentences, shared.
     *
     * @return list<string>
     */
    private static function coverageNotes(array $coverage): array
    {
        $notes = [];

        if ($coverage['excluded'] !== []) {
            $notes[] = __('Stores left out because their financial record cannot vouch for any period: :count.', [
                'count' => self::ltr(number_format(count($coverage['excluded']))),
            ]);
        }

        /* ONLY WHEN A START DATE IS ACTUALLY SHOWN -- `payments()` records the state this guards:
           a store can be included with an incomplete record and no verified start, and a sentence
           about "the latest start among the stores included" would then describe a date the reader
           cannot see. */
        if (! $coverage['allComplete'] && $coverage['verifiedFrom'] !== null) {
            $notes[] = __('The period shown is the latest start among the stores included, because a total across stores is only as complete as its least complete contributor.');
        }

        if ($coverage['undatedWithoutRow'] > 0) {
            $notes[] = __('Orders with no financial record and no date, which no period can include or exclude: :count.', [
                'count' => self::ltr(number_format($coverage['undatedWithoutRow'])),
            ]);
        }

        return $notes;
    }

    /** No store has a readable financial record — `payments()`'s own words. */
    private static function noLedgerBlock(): array
    {
        return [
            'rows' => [],
            'period' => __('not yet available'),
            'hint' => __('No store has a financial record this view can read, so there is nothing to total. Nothing is reconstructed.'),
        ];
    }

    /** No store exists at all — `redemptions()`'s own words, for the movement-record blocks. */
    private static function noStoreBlock(): array
    {
        return [
            'rows' => [],
            'period' => __('not yet available'),
            'hint' => __('No store exists yet, so there is nothing to total. Nothing is reconstructed.'),
        ];
    }

    /**
     * THE ONE SENTENCE THE "CURRENCY NOT RECORDED" ROW NEEDS, shared by both money tables because
     * both have the row and both were silent about it.
     *
     * MEASURED BY AN INDEPENDENT FINANCIAL REVIEW, and it refuted this class's own claim that
     * currencies are never added. `MetricResult::make()` re-keys every bucket through
     * `CurrencySymbol::code()`, which yields three uppercase letters or an empty string -- so EVERY
     * unparseable value collapses into the single `UNKNOWN_CURRENCY` key and is summed there. That
     * is not a rare state: `store_order_financials.currency_code` is written from the per-store
     * `defult_currancy` setting, which `FIN-SYM` measured to hold SYMBOLS on real rows (owner
     * decision `D-N34` covers the rows already written). Two stores whose settings hold `$` and
     * `ل.س` therefore land in one row and are added.
     *
     * The review drove it: `+1000.00` from a dollar store and `-2000.00` from a Syrian-pound store
     * rendered as ONE row reading `-1,000.00`, under a caption saying the rows are not added
     * together. For payments the row is merely inflated, because money collected is never negative;
     * for a margin the sum can REVERSE THE SIGN and show a platform-wide loss where the truth is a
     * gain in one currency and a loss in another.
     *
     * WHAT IS NOT DONE HERE, deliberately: the fold itself is not changed. It lives in
     * `MetricResult`, every money surface in the product shares it, and splitting the bucket by the
     * raw stored value would change what `/finance` and `/analytics` report as well -- a change to
     * a shipped financial definition, which is the owner's. So the row stays and says what it is.
     */
    private static function unknownCurrencyRowNote(): string
    {
        return __('The row labelled "Currency not recorded" holds records whose currency this product never stored. Those amounts are added together even where the stores that produced them use different currencies, so that row is not a figure to rely on; every other row is in the single currency it names.');
    }

    private static function ltr(string $number): string
    {
        return "\u{2066}" . $number . "\u{2069}";
    }
}
