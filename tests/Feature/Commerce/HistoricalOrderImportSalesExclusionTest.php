<?php

namespace Tests\Feature\Commerce;

use App\Models\Order;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\StripsSourceComments;

/**
 * DATA-005 / DATA-007 — HISTORICAL ORDERS MUST NOT COUNT AS NEW SALES.
 * =================================================================================================
 *
 * Two approved decisions meet here, and the pair is the whole point:
 *
 *   `DATA-005`  استيراد آمن للمنتجات والعملاء والمخزون والطلبات التاريخية
 *               Safe import of products, customers, stock and HISTORICAL ORDERS.
 *   `DATA-007`  عدم احتساب الطلبات التاريخية كمبيعات جديدة
 *               Historical orders must NOT count as new sales.
 *
 * If DATA-005's importer lands and DATA-007 is forgotten, every revenue figure in the product is
 * wrong on the day a merchant migrates in five years of history — the dashboard's gross sale, the
 * reports, the Flutter app's totals and the platform's own SaaS figures all at once, with no error
 * and no way for the merchant to tell. So DATA-007 is a PRECONDITION on DATA-005's design rather
 * than a filter that can be added afterwards, and this file measures the three facts that decide
 * how expensive it is.
 *
 * =================================================================================================
 *  WHAT IS TRUE TODAY, MEASURED — AND WHY THIS FILE BUILDS NOTHING
 * =================================================================================================
 *
 * FACT 1. THERE IS NO HISTORICAL-ORDER IMPORT. Measured: the eight `Imports/` classes across all 70
 * modules are products, brands, labels, main and sub categories, countries, states and cities.
 * There is no order importer anywhere in `app/`, `packages/workdo/<module>/src/app/Imports/` or `routes/`,
 * and no `is_historical`, `imported_at` or `import_source` column on `orders`. So DATA-007 is
 * VACUOUSLY SATISFIED: nothing can be double-counted because nothing is imported. That is a real
 * disposition and it is NOT the same as "done" — DATA-005's importer is missing functionality, and
 * the day it exists this test's first assertion fails and tells whoever wrote it to read the rest.
 *
 * FACT 2. A FUTURE IMPORTER CANNOT LAND SILENTLY, and this is existing protection rather than a
 * hope. `orders.order_source` (P2-04-11, owner-approved 2026-10-28) records WHICH PATH created an
 * order, with **no column default** precisely so an unstamped writer leaves NULL rather than
 * claiming a provenance nobody established. `OrderSourceWriterCensusTest` then holds the door: it
 * asserts an EXACT count of order writers and that each stamps a value from `Order::SOURCES`. A
 * historical-order importer would be writer number 21 and would have no vocabulary entry, so it
 * fails that census twice before it can ship. Asserted here so the dependency is recorded rather
 * than assumed.
 *
 * FACT 3. AND THIS IS THE FINDING: THERE IS NO SINGLE PLACE TO PUT THE EXCLUSION. `Metric`'s
 * docblock says its four accessors are the only raw queries a metric can reach, and they are
 * `final` so a subclass cannot obtain an unscoped builder. That is a genuine chokepoint — FOR THE
 * METRIC LAYER. It is not the only thing that sums an order. Measured below: order money is
 * aggregated at sites OUTSIDE `app/Support/Metrics/`, in `ReportController` ("Gross Sale"),
 * `HomeController` (the merchant dashboard's own gross sale), `Api/DashboardController` (what the
 * shipped Flutter app shows) and TWO models — `ActivityLog::totalspend()` and
 * `Customer::total_spend()`. Each one would count an imported historical order as a new sale.
 *
 * ("three models" until 2026-11-27, and it was never right: the declared list has held exactly two
 * `app/Models/` entries since it was written. Corrected while re-keying the census, because a
 * figure in the prose beside a measurement is read as part of it.)
 *
 * SO THE COST OF DATA-007 IS KNOWN RATHER THAN GUESSED, and that is what this file delivers:
 * the exclusion is not one line at a chokepoint, it is the metric accessors PLUS every site in the
 * census below. A future author who assumes `Metric` is the only door will leave the merchant
 * dashboard and the Flutter app wrong.
 *
 * =================================================================================================
 *  WHY THE VOCABULARY IS NOT WIDENED HERE
 * =================================================================================================
 *
 * The obvious move is a fourth `Order::SOURCE_HISTORICAL_IMPORT`, which the column was explicitly
 * designed to allow — its migration says the vocabulary "is expected to widen, and widening an
 * application-level allowlist is additive where widening a MySQL enum is a schema change".
 *
 * IT IS NOT DONE IN THIS CHANGE, for a reason that is about ownership rather than engineering.
 * `Order::SOURCES` is asserted as an EXACT SET by `OrderSourceWriterCensusTest`
 * (`assertSame(['pos', 'manual', 'phone', 'chat', 'storefront'], Order::SOURCES)` — five values
 * since `ORD-007` widened it on 2026-12-05 with the two merchant-stated conversation channels the
 * plan's §04-C clause names; THE COST THIS SECTION PREDICTED WAS REAL AND IS NOW PAID, which is
 * worth recording rather than deleting: widening took edits to three test files in three
 * workstreams' trees, exactly as stated, and none of them was dead scaffolding because the plan
 * asks for the channels by name. An IMPORT value would still be the separate decision below:
 * `phone` and `chat` are things a merchant SAYS about an order they typed, and a historical import
 * is a provenance nobody witnessed), iterated by
 * `OrderSourceAttributionTest`, `OrdersByChannelTest` and `OrderSourceBreakdownFoldsSpellingsTest`,
 * read by a MySQL verification script, and it drives the merchant order list's FILTER through
 * `OrderDataTable` and `TableFilterMemory` — so a fourth value is a user-visible filter option on a
 * Phase 02 surface and edits to four other workstreams' test files. Landing dead scaffolding plus
 * those edits, for an importer that does not exist, buys nothing and costs an integration conflict.
 * The precise change set is reported to the coordinator instead, to land WITH DATA-005's importer.
 *
 * WHAT THIS FILE THEREFORE IS: verification, not implementation. It records the three facts above
 * as executed assertions so that the next person to touch order import inherits a measurement
 * rather than a guess, and so that the day the importer arrives, this file fails.
 */
final class HistoricalOrderImportSalesExclusionTest extends SecurityTestCase
{
    use RefreshDatabase;
    use StripsSourceComments;

    /**
     * EVERY SITE THAT AGGREGATES ORDER MONEY OUTSIDE `app/Support/Metrics/`, measured 2026-11-26,
     * RE-KEYED 2026-11-27 ON THE METHOD RATHER THAN THE LINE.
     *
     * Each is a place a historical order would be counted as a new sale. The value is what the site
     * feeds and how many aggregations it holds, because "13 sites" is not actionable and "the
     * merchant dashboard's gross sale, twice" is.
     *
     * =============================================================================================
     *  WHY THE KEY IS A METHOD NOW. IT WAS `file:line`, AND TWO OF THE TEN WENT STALE IN ONE DAY.
     * =============================================================================================
     *
     * `HomeController.php:2123` and `:2138` were correct when this census was written and were
     * `:2185` and `:2200` the next day. Both lines are BYTE-IDENTICAL to the citing commit's own
     * tree (`git show 0628e8fdf:app/Http/Controllers/HomeController.php` at 2123 and 2138), so
     * nothing about the subject changed: 62 lines were inserted ABOVE them by three commits that
     * touched neither —
     *     a422c18f3  CUST-003, an unpublished product must not be offered     +13 −1
     *     3d72820e6  ADM-001/ADM-002, one operator definition and Store 360   +29 −1
     *     8cb288150  GAP-231, the two operator rankings count settled only    +22 −0
     * = +62 exactly. CLAUDE.md §3's convention exists for this: *cite the METHOD, not the line. It
     * cannot drift and a grep finds it.*
     *
     * AND THE DRIFT HAD TO BE MEASURED AGAINST THE CITING COMMIT'S OWN TREE, NOT `HEAD~1`, which
     * CLAUDE.md also records: 88 commits separate `0628e8fdf` from HEAD, exactly FIVE touch this
     * file, and `git diff HEAD~1 HEAD`, `HEAD~2 HEAD` and `HEAD~3 HEAD` all report it unchanged —
     * so any of those three parents would have shown a drift of zero while the real drift was 62.
     *
     * A METHOD KEY ALONE IS NOT ENOUGH, AND THAT IS MEASURED TOO. Three of the ten sites share a
     * method with another: `file::method()` alone is 7 distinct keys for 10 sites
     * (`best_selling_brand_chart`, `order_reports_chart` and `order_reports_chart_data` hold two
     * each — a per-date series and a running total). So the declared value carries the COUNT, and
     * `test_the_metric_layer_is_not_the_only_place_order_money_is_summed` asserts the method set
     * AND the count per method in both directions: a new aggregation inside an existing method
     * moves its count, and a new method appears as a new key. The failure message names the
     * matched lines, so a reader still gets the code without the key having to embed it.
     *
     * (`file::method()` plus the matched LINE TEXT would also be 10 distinct keys — measured. It is
     * not used because it would make each declared key a 130-character copy of the expression it
     * points at, which drifts on any reformat of that line, and a key nobody can read is not a
     * better citation than one that is merely coarse.)
     *
     * @var array<string, array{sites: int, feeds: string}>  "file::method()" => how many, and what it feeds
     */
    private const AGGREGATION_SITES = [
        /* IN THE CENSUS'S OWN `ksort` ORDER, declared rather than sorted in the assertion, so the
           diff a reader is shown on a failure is a one-line insertion rather than a reordering. */
        /* REMOVED 2026-12-06 [`P05-04`, lane L]: both admin-API sites held
           `Order::withoutReissues(Order::where('customer_id', ...)->where('store_id', ...))` summed
           and counted INLINE, attributing by `customer_id` alone. They now call
           `Customer::Ordercount()`/`total_spend()`/`aov()`, so the only order aggregation left in
           that controller's two customer handlers is the one this census already tracks through the
           model. THE EXCLUSION IS STRENGTHENED, NOT WEAKENED: the predicate is now applied in
           `CustomerOrderValue::forOrders()` (declared below) where no caller can omit it, where
           both inline copies had to repeat it. The reason they GO rather than MOVE is the same as
           the `ReportController` note below -- a figure read through a model method names no money
           column, so axis 1 cannot see it; axis 2 sees the resolver instead, which is why that axis
           exists. `tests/Feature/Merchant/CustomerAverageOrderValueTest` DRIVES both endpoints. */
        'app/Http/Controllers/HomeController.php::best_selling_brand_chart()' => [
            'sites' => 2, 'feeds' => 'THE MERCHANT DASHBOARD gross-sale series, and its total',
        ],
        /* REMOVED 2026-12-06 [`P05-05`, lane L]: the two `ReportController` chart handlers held
           two sites each -- `$GrossSaleTotal[] = Order::newSales()->whereDate(...)->get()->sum('final_price')`
           and the matching `$TotalgrossSale +=` -- both in their `seven-day` branch, and BOTH
           STATEMENTS NO LONGER EXIST. That branch re-queried the same date's orders eight times
           per iteration for money it had already hydrated into `$ordersForDate`; the money is now
           accumulated in that existing loop, because the per-order currency decision `P05-05`
           introduces cannot be made by a `->sum('final_price')` over a fresh query.

           THE EXCLUSION IS NOT WEAKENED BY THE REMOVAL AND THAT IS WHY THE ENTRIES GO RATHER THAN
           MOVE. `$ordersForDate` is itself `Order::newSales()`, so every figure accumulated from it
           carries the same predicate the deleted statements carried -- and it is the collection
           this census's own behavioural cases already drive. What changed is that the money no
           longer names `final_price` on a QUERY line in these two methods, so axis 1 cannot see
           it, which is exactly the blindness the `Customer::Ordercount()` note below records in the
           other direction: A FIGURE COMPUTED IN PHP IS INVISIBLE TO A CENSUS OVER QUERY SPELLINGS.
           The instrument that holds these two handlers now is
           `tests/Feature/Reports/OrderReportChartsCurrencyTest` and the `DATA-007` cases in
           `OrderReportChartsCoverOneOrderSetTest`, which DRIVE them. */
        'app/Models/ActivityLog.php::totalspend()' => [
            'sites' => 1, 'feeds' => 'SUM(final_price) and COUNT(*) per activity window',
        ],
        /* MOVED HERE 2026-12-06 [`P05-04`, lane L] from `Ordercount()` and `total_spend()`, which
           held one site each. `P05-04` collapsed the order count, the order value and their
           quotient into ONE resolver -- they share a predicate, so computing them apart is how a
           narrowed numerator over an unnarrowed denominator happened in the first place (the
           2026-12-05 note those two entries carried). This method is the only place
           `ownStoreOrders()` is now named, which is exactly what axis 2 is for.

           AXIS 2 IS THE ONLY AXIS THAT SEES IT, and that is worth stating because it is the
           closing argument for having added axis 2: this method names no money column at all. */
        'app/Models/Customer.php::orderValue()' => [
            'sites' => 1, 'feeds' => "every customer order figure -- the count, the order value and the average -- on the list, its FILTER axis, the grid fragment, the detail screen and THE SHIPPED FLUTTER ADMIN APP",
        ],
        /* ADDED 2026-12-06 [`P05-04`, lane L]: the grouped aggregate itself. One
           `GROUP BY currency_code` replaces four inline aggregations, and `withoutReissues()` is
           applied HERE rather than by the caller, so `DATA-007` cannot be dropped by a future
           caller that forgets it. Axis 1 sees it (`SUM(final_price)` inside the projection). */
        'app/Support/Customers/CustomerOrderValue.php::forOrders()' => [
            'sites' => 1, 'feeds' => "the one aggregate behind Customer::Ordercount(), ::total_spend() and ::aov()",
        ],
        /* ADDED 2026-12-12 [`MKT-005`, wave-4 loyalty]: the VIP spend-tier dynamic-segment rule.
           `SegmentDefinition::applySpend()` sums `COALESCE(SUM(orders.final_price), 0)` over a
           customer's own orders, scoped to ONE `orders.currency_code` (a bound WHERE applied
           BEFORE the SUM, never a naive cross-currency total), store-scoped and non-guest. Axis 1
           sees the `SUM(orders.final_price)` in the projection. Import-exclusion is VACUOUS today
           (Fact 1: no order importer exists); when one lands, Fact 1 fails and forces the decision
           here too -- whether a customer's imported historical orders count toward a VIP tier. */
        'app/Support/Segments/SegmentDefinition.php::applySpend()' => [
            'sites' => 1, 'feeds' => "the MKT-005 VIP spend-tier dynamic-segment rule -- a customer's own placed-order spend, per store and per currency",
        ],
    ];

    /**
     * The spellings that aggregate an order set into a money figure.
     *
     * TWO DECIDABLE AXES, NOT A LIST OF DANGEROUS SPELLINGS. CLAUDE.md §3's rule says such a list
     * is always short by one, and the safe set here is not enumerable — "every expression that
     * does not aggregate an order" is unbounded. So the SCOPE is narrowed instead, to things that
     * can be decided by reading one line:
     *
     *   1. `final_price` inside an aggregate — the column every order-money sum uses;
     *   2. `ownStoreOrders()` — the single resolver that decides which orders are one customer's.
     *
     * AXIS 2 WAS ADDED ON 2026-12-05 AND IT IS THERE BECAUSE AXIS 1 ALONE MISSED A LIVE DEFECT.
     * `Customer::Ordercount()` is `ownStoreOrders()->count()`. It never names `final_price`, so it
     * was STRUCTURALLY INVISIBLE to this census — and it is the DENOMINATOR of the average order
     * value whose numerator, `total_spend()`, this census did cover. The first DATA-007 pass
     * narrowed the numerator, left the denominator, and halved every reissued customer's AOV; the
     * census stayed green throughout, because a `->count()` cannot match a pattern about a money
     * column.
     *
     * The lesson generalises past this one method: A MONEY FIGURE IS A PAIR, AND A CENSUS THAT
     * WATCHES ONLY THE AMOUNT WILL BLESS A NARROWED NUMERATOR OVER AN UNNARROWED DENOMINATOR.
     * Keying the second axis on the shared RESOLVER rather than on `count(` is what makes it
     * closed: any future aggregate over a customer's orders — `count`, `avg`, `min`, whatever
     * nobody has thought of — routes through that one method and is caught, while the thousands of
     * unrelated `->count()` calls in `app/` are not swept in. A quick measurement of the
     * alternative: matching aggregates over any order-shaped receiver returns 63 lines, most of
     * them `is_guest` and `delivered_status` splits this requirement does not govern, which is a
     * classification exercise rather than a ratchet.
     *
     * THE RESOLVER'S OWN DECLARATION IS NOT A SITE, hence the `(?<!function )`: without it the
     * line `private function ownStoreOrders()` matches itself, and the census would demand a
     * disposition for the definition of the very method it is tracking calls to. A case below
     * pins that, because a self-matching census is satisfied by its own subject.
     *
     * The test below asserts the pattern is not vacuous in both directions, on both axes.
     */
    private const AGGREGATES_ORDER_MONEY = '/(?:SUM\(\s*`?(?:orders\.)?final_price`?\s*\)|sum\(\s*[\'"]final_price[\'"]\s*\)|(?<!function )ownStoreOrders\(\s*\))/i';

    /**
     * @return array<string, list<string>> "file::method()" => the matched lines, over app/ with
     *                                     comments stripped
     */
    private function aggregationSites(): array
    {
        $found = [];

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator(app_path(), \FilesystemIterator::SKIP_DOTS)
        );

        foreach ($iterator as $file) {
            if (! $file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }

            $relative = ltrim(str_replace(base_path(), '', $file->getPathname()), '/');

            /*
             * `app/Support/Metrics/` IS EXCLUDED, and that is the census's whole shape: the metric
             * layer's four accessors ARE a chokepoint, so one change there covers all of it. This
             * measures what that change would NOT cover.
             */
            if (str_starts_with($relative, 'app/Support/Metrics/')) {
                continue;
            }

            $lines = explode("\n", $this->sourceWithoutComments($relative));

            foreach ($lines as $index => $line) {
                if (! preg_match(self::AGGREGATES_ORDER_MONEY, $line)) {
                    continue;
                }

                $found[$relative . '::' . $this->enclosingMethod($lines, $index) . '()'][] = trim($line);
            }
        }

        ksort($found);

        return $found;
    }

    /**
     * The name of the method a matched line sits in, by scanning BACK to the nearest named
     * `function`.
     *
     * NOT A PHP PARSER, and the two ways that matters are both deliberate. A CLOSURE cannot be
     * mistaken for the enclosing method: `function (` and `fn (` have no name, so the pattern
     * requires a word character after `function` and scans past them to the real declaration.
     * And a line that sits in no method at all answers `?`, which is a key no declaration below
     * carries, so it FAILS loudly rather than being silently attributed to the method above the
     * class.
     *
     * @param  list<string>  $lines
     */
    private function enclosingMethod(array $lines, int $index): string
    {
        for ($i = $index; $i >= 0; $i--) {
            if (preg_match('/function\s+(\w+)\s*\(/', $lines[$i], $m) === 1) {
                return $m[1];
            }
        }

        return '?';
    }

    /**
     * FACT 1 — there is no historical-order import, so DATA-007 is vacuously satisfied today.
     *
     * THE DAY THIS FAILS IS THE DAY IT MATTERS. If an order importer appears, this test fails and
     * the failure message is the handover: it names the other two facts and the exclusion cost.
     */
    public function test_no_historical_order_import_exists_so_nothing_can_be_counted_twice_yet(): void
    {
        $importers = [];

        foreach (glob(base_path('packages/workdo/*' . '/src/app/Imports/*.php')) ?: [] as $path) {
            $importers[] = basename($path);
        }

        sort($importers);

        $this->assertSame([
            'BrandImportData.php',
            'CityImportData.php',
            'CountryImportData.php',
            'LabelImportData.php',
            'MaincategoryImportData.php',
            'ProductsImportData.php',
            'StateImportData.php',
            'SubcategoryImportData.php',
        ], $importers,
            "AN IMPORTER HAS BEEN ADDED OR REMOVED. If it imports ORDERS, DATA-007 stops being "
            . "vacuous and becomes load-bearing: historical orders must not count as new sales, and "
            . "this file's other two tests say what that costs -- the Metric accessors are NOT the "
            . 'only door, and the merchant dashboard, the reports and the shipped Flutter app each '
            . 'sum order money themselves.');

        /*
         * AND NO COLUMN ON `orders` MARKS ONE EITHER, so there is no half-built mechanism somebody
         * might believe is already doing the job. Through `Schema::hasColumn()` against the live
         * migrated schema, because CLAUDE.md records that the migrations are not the schema.
         */
        foreach (['is_historical', 'is_historical_import', 'imported_at', 'import_source'] as $column) {
            $this->assertFalse(Schema::hasColumn('orders', $column),
                "`orders.{$column}` exists, so a historical-order marker has been added. Every site "
                . 'in AGGREGATION_SITES must now exclude it, not just the metric layer.');
        }
    }

    /**
     * FACT 2 — the gate that stops a future importer landing silently is real, and still shut.
     *
     * This is the one piece of DATA-007 that is already BUILT, by Phase 02's P2-04-11, and it was
     * never traced to the decision. It is asserted here rather than described, because a dependency
     * on another test's behaviour is worth failing on.
     */
    public function test_the_order_source_gate_would_catch_a_historical_importer_before_it_shipped(): void
    {
        $this->assertTrue(Schema::hasColumn('orders', 'order_source'),
            'the column DATA-007 would hang off does not exist in this schema, so the gate below is '
            . 'vacuous');

        /*
         * NO DEFAULT is the load-bearing property: an unstamped writer must leave NULL rather than
         * silently claim a provenance. Measured off the migration, which is the only place the DDL
         * is stated, and paired with the live-schema check above.
         */
        $migration = $this->sourceWithoutComments(
            'database/migrations/2026_10_28_000001_add_order_source_to_orders_table.php'
        );

        $this->assertMatchesRegularExpression('/string\(\s*[\'"]order_source[\'"]\s*,\s*20\s*\)\s*->nullable\(\)/', $migration,
            'order_source is no longer a nullable string(20) with no default. A DEFAULT would make '
            . 'an unstamped historical importer claim a real provenance instead of reading as '
            . 'unrecorded.');
        $this->assertStringNotContainsString('->default(', $migration,
            'the order_source migration now sets a default, which is the fabrication its own '
            . "approval forbids and would let a historical import inherit a sales-counted source.");

        /*
         * THE VOCABULARY NOW HAS AN ENTRY FOR A HISTORICAL IMPORT, AND THIS ASSERTION HAS BEEN
         * DISCHARGED RATHER THAN RELAXED.
         *
         * It used to read `assertSame(['pos','manual','storefront'], Order::SOURCES)` with the
         * message *"if a historical-import value was added, DATA-007 is now live and every
         * AGGREGATION_SITES entry must exclude it."* `Order::SOURCE_IMPORT` was added, so that
         * condition fired exactly as designed — and the obligation it names was then DONE rather
         * than argued away: all seven `AGGREGATION_SITES` entries now narrow their order queries,
         * and `test_every_aggregation_site_excludes_orders_that_are_not_new_sales()` below asserts
         * it site by site. The tripwire has become the enforcement it was written to demand.
         *
         * WHAT IS PINNED HERE INSTEAD IS THE PARTITION, which is the property that keeps the money
         * rule honest as the vocabulary grows: every member of `SOURCES` must be classified as a
         * sale or not a sale. An unclassified member counts as a sale by default, which is how a
         * figure moves without anyone deciding that it should.
         */
        /* THE VOCABULARY IS THE MERGED SIX, and lane C's assertion of five is kept in spirit
           rather than in text: it said "if a historical-import value was added, DATA-007 is now
           live", which was a true statement about a tree in which `import` did not yet exist.
           Both halves are now live at once and the list says so. */
        /* AND THE SEVENTH, `channel`, ARRIVED 2026-12-06 (`CHAN-004`) -- AND THIS PAIR DID ITS JOB
           AGAIN: a sales-channel order is a LIVE sale, so it went into `SALE_SOURCES` and
           `NON_SALE_SOURCES` is unchanged below. The near-miss worth recording is that `channel`
           and `import` read as neighbours and the money rule treats them as opposites: putting a
           channel order in `NON_SALE_SOURCES` would have deleted real trade from every sales
           figure, and the deletion would grow as the channel sold more. */
        $this->assertSame(['pos', 'manual', 'phone', 'chat', 'storefront', 'channel', 'import'], Order::SOURCES,
            'the order_source vocabulary has changed. A new member must be classified into exactly '
            . 'one of SALE_SOURCES and NON_SALE_SOURCES by the assertion below -- which is the '
            . 'point of this pair, since the money rule reads only the second set.');

        $this->assertSame(
            [],
            array_merge(
                array_diff(Order::SOURCES, Order::SALE_SOURCES, Order::NON_SALE_SOURCES),
                array_diff(array_merge(Order::SALE_SOURCES, Order::NON_SALE_SOURCES), Order::SOURCES),
            ),
            'the order_source vocabulary and its sale/not-a-sale partition disagree. Every member '
            . 'of Order::SOURCES must be in exactly one of SALE_SOURCES and NON_SALE_SOURCES, and '
            . 'a new member must be classified deliberately. THIS ASSERTION EARNED ITS KEEP IN THE '
            . 'MERGE THAT ADDED `phone` and `chat`: both arrived on a branch that had never seen '
            . 'this partition, so both were unclassified on the merged tree and nothing else in '
            . 'the suite would have said so.');

        $this->assertSame(['import'], Order::NON_SALE_SOURCES,
            'the set of sources that are NOT new sales has changed. Every AGGREGATION_SITES entry '
            . 'reads it through Order::onlyNewSales(), so widening it is safe -- but narrowing it '
            . 'means a population that used to be excluded from every sales figure is now counted, '
            . 'which is a money change and must be deliberate.');

        $this->assertNull(Order::orderSourceLabel('historical_import'),
            'an unrecognised source now has a merchant-facing label, so a historical import could '
            . 'be presented as an ordinary order');

        $census = $this->sourceWithoutComments('tests/Unit/Database/OrderSourceWriterCensusTest.php');

        $this->assertMatchesRegularExpression('/MEASURED_WRITERS\s*=\s*\d+/', $census,
            'OrderSourceWriterCensusTest no longer asserts an exact writer count, so a new order '
            . 'writer -- a historical importer among them -- could be added without being seen. '
            . 'That census is the gate this decision leans on.');
    }

    /**
     * FACT 3 — THE FINDING. The metric layer is a chokepoint; it is not the only door.
     *
     * Asserted as a set in both directions: a new place that sums order money fails here, and a
     * declared site that stops summing fails here too, so the cost estimate cannot rot.
     */
    public function test_the_metric_layer_is_not_the_only_place_order_money_is_summed(): void
    {
        $sites = $this->aggregationSites();

        /*
         * THE METHOD SET AND THE COUNT PER METHOD, IN ONE TWO-DIRECTIONAL COMPARISON. A new method
         * appears as a new key; a new aggregation inside an existing method moves its count. The
         * matched lines go in the MESSAGE rather than the key, so re-keying on the method (see
         * `AGGREGATION_SITES`) cost a reader nothing: they still get the code, and the key no
         * longer goes stale when 62 lines are inserted above it.
         */
        $measured = array_map('count', $sites);
        $declared = array_map(fn (array $entry) => $entry['sites'], self::AGGREGATION_SITES);

        $lines = [];

        foreach ($sites as $key => $matched) {
            foreach ($matched as $line) {
                $lines[] = $key . '  ' . $line;
            }
        }

        $this->assertSame($declared, $measured,
            "the set of order-money aggregations outside app/Support/Metrics/ has changed. These\n"
            . "are the sites a historical-order exclusion must reach IN ADDITION to the Metric\n"
            . "accessors; add the new one with what its figure feeds, or remove the stale entry.\n"
            . "What the sweep found:\n  " . implode("\n  ", $lines));

        $this->assertGreaterThan(1, array_sum($measured),
            'if this ever reaches zero the metric layer really IS the only door and DATA-007 '
            . 'becomes a one-place change -- which would be good news worth noticing rather than '
            . 'a test to delete.');

        /*
         * WHAT THIS STILL CANNOT SEE, stated rather than implied: REPLACING one aggregation with a
         * different one inside the same method keeps the count and passes. That is not a
         * regression from the `file:line` key this replaced -- that version's `assertSame` compared
         * KEYS only, so a changed expression on an unchanged line passed it too. Catching it would
         * mean declaring the expressions, which is the 130-character key `AGGREGATION_SITES`
         * explains and rejects. What matters for DATA-007 is that no site is ADDED unnoticed, and
         * both keys catch that.
         */
    }

    /**
     * THE PREMISE THAT THE PATTERN IS NOT VACUOUS, in both directions.
     *
     * A census over a regex needs this: a pattern that matched nothing would make Fact 3 read as
     * "the metric layer is the only door", which is the comfortable and wrong answer.
     */
    public function test_the_premise_that_the_aggregation_pattern_matches_what_it_claims(): void
    {
        foreach ([
            "->select(\\DB::raw('SUM(final_price) as total_price'))",
            "return \$this->ownStoreOrders()->sum('final_price');",
            '->selectRaw("SUM(orders.final_price) as revenue")',
            '->selectRaw("SUM(`final_price`)")',
        ] as $spelling) {
            $this->assertMatchesRegularExpression(self::AGGREGATES_ORDER_MONEY, $spelling, $spelling);
        }

        foreach ([
            "\$order->final_price = 10;",
            "->where('final_price', '>', 0)",
            "'final_price' => \$total,",
            "->sum('delivery_price')",
        ] as $spelling) {
            $this->assertDoesNotMatchRegularExpression(self::AGGREGATES_ORDER_MONEY, $spelling, $spelling);
        }
    }

    /**
     * AND THE EXCLUSION, WHEREVER IT LANDS, HAS A COLUMN TO KEY ON that really discriminates.
     *
     * Driven rather than asserted: two orders in one store, one stamped `storefront` and one left
     * NULL, and a `whereNotIn('order_source', [...])` predicate separates them. This is the shape a
     * future exclusion will take, proved to work against the real schema before anybody relies on
     * it — and it also proves the NULL case, which is the one that bites: in SQL,
     * `order_source NOT IN ('historical_import')` is UNKNOWN for a NULL row and EXCLUDES it, so a
     * naive exclusion predicate would silently drop every pre-2026-10-28 legacy order from sales.
     */
    public function test_an_exclusion_predicate_on_order_source_must_be_null_safe_or_it_drops_every_legacy_order(): void
    {
        [, $store] = $this->makeTenant();

        $stamped = $this->makeOrder($store, ['order_source' => Order::SOURCE_STOREFRONT]);
        $legacy = $this->makeOrder($store, ['order_source' => null]);

        $this->assertNotNull($stamped->id);
        $this->assertNull(Order::withoutGlobalScopes()->whereKey($legacy->id)->value('order_source'),
            'the fixture could not create an order with no source, so the NULL case below is not '
            . 'being measured');

        $base = fn () => \Illuminate\Support\Facades\DB::table('orders')->where('store_id', $store->id);

        /*
         * THE NAIVE PREDICATE. It keeps the stamped order and LOSES the legacy one -- not because
         * the legacy order is historical, but because NULL is not comparable. Measured, not
         * reasoned about, and this is the defect a future DATA-007 change is most likely to ship.
         */
        $naive = $base()->whereNotIn('order_source', ['historical_import'])->pluck('id')->all();

        $this->assertSame([$stamped->id], array_map('intval', $naive),
            'a plain whereNotIn no longer drops the NULL-source order. If the engine or the column '
            . 'changed, the null-safe form below may no longer be necessary -- check before '
            . 'simplifying any exclusion that relies on this.');

        /*
         * THE NULL-SAFE FORM, which is what DATA-007 actually needs: exclude the historical source
         * and KEEP everything whose source is unrecorded, because a legacy order is a real sale.
         */
        $safe = $base()
            ->where(function ($query) {
                $query->whereNull('order_source')
                    ->orWhereNotIn('order_source', ['historical_import']);
            })
            ->pluck('id')
            ->all();

        sort($safe);
        $expected = [$stamped->id, $legacy->id];
        sort($expected);

        $this->assertSame($expected, array_map('intval', $safe),
            'the null-safe exclusion does not keep both a stamped and a legacy order, so it is not '
            . 'the right shape for DATA-007 either');
    }

    /**
     * FACT 3, DISCHARGED — EVERY DECLARED AGGREGATION SITE NOW EXCLUDES WHAT IS NOT A NEW SALE.
     *
     * This is the obligation the vocabulary assertion above names and used to only warn about.
     * `Order::SOURCE_IMPORT` exists, so `DATA-007` is live rather than vacuous, and the finding
     * this file recorded — *"the Metric accessors are NOT the only door"* — has been acted on at
     * every one of the ten sites across the seven methods it measured.
     *
     * TWO SANCTIONED PREDICATES, AND THE SAFE SET IS WHAT IS ENUMERATED (CLAUDE.md §3). A
     * dangerous-spellings list would be short by the next way somebody writes an unguarded sum;
     * this requires every aggregating STATEMENT to carry one of exactly two names:
     *
     *   - `Order::onlyNewSales()` / the `newSales()` scope — a SALES figure. Excludes a reissue
     *     AND an imported historical order.
     *   - `Order::withoutReissues()` — a HISTORY figure (a customer's lifetime spend, an activity
     *     window). Excludes the duplicate row only, because imported history IS money that
     *     customer really spent and hiding it would make a migration look like a loss.
     *
     * SCOPED TO THE STATEMENT, NOT THE LINE OR THE METHOD. The line is too narrow — three of these
     * sites put the aggregate on a later line than the predicate (`->sum('final_price')` after a
     * wrapped builder) — and the method is too wide, because a method with one narrowed query and
     * one bare one would pass. The window is the matched line back to the previous statement
     * boundary, which is exactly the expression being aggregated.
     */
    public function test_every_aggregation_site_excludes_orders_that_are_not_new_sales(): void
    {
        $unguarded = [];

        foreach (array_keys(self::AGGREGATION_SITES) as $site) {
            [$relative, $method] = explode('::', $site);
            $method = rtrim($method, '()');

            $lines = explode("\n", $this->sourceWithoutComments($relative));

            foreach ($lines as $index => $line) {
                if (preg_match(self::AGGREGATES_ORDER_MONEY, $line) !== 1) {
                    continue;
                }

                if ($this->enclosingMethod($lines, $index) !== $method) {
                    continue;
                }

                if (! $this->carriesASalesPredicate($this->statementAround($lines, $index))) {
                    $unguarded[] = $site . '  ->  ' . trim($line);
                }
            }
        }

        $this->assertSame([], $unguarded,
            "an order-money aggregation carries NEITHER sanctioned predicate, so it counts a row "
            . "that is not a new sale:\n  " . implode("\n  ", $unguarded)
            . "\n\nDATA-007: historical orders must not count as new sales, and a reissue "
            . '(`OrderReplacement` copies every economic value onto a second row) is one sale '
            . 'written twice. Wrap the query in Order::onlyNewSales() for a SALES figure, or '
            . 'Order::withoutReissues() for a customer-history figure, and say at the call site '
            . 'which you chose.');
    }

    /**
     * THE DETECTOR IS NOT VACUOUS, IN BOTH DIRECTIONS.
     *
     * A census that cannot fail is the failure mode CLAUDE.md records most often here, so the
     * predicate matcher is driven over a bare statement (must be caught), the two sanctioned
     * shapes (must pass) and a lookalike that only MENTIONS the name in a string (must be caught),
     * because the real guard reads source and a near-miss spelling is how one of these decays.
     */
    public function test_the_predicate_detector_catches_a_bare_aggregation(): void
    {
        $this->assertFalse($this->carriesASalesPredicate(
            "\$t = Order::where('store_id', 1)->sum('final_price');"),
            'a bare order-money sum reads as guarded, so this census would pass over the very '
            . 'shape it exists to find');

        $this->assertTrue($this->carriesASalesPredicate(
            "\$t = Order::newSales()->where('store_id', 1)->sum('final_price');"),
            'the sales scope is not recognised, so every narrowed site would be reported as a gap');

        $this->assertTrue($this->carriesASalesPredicate(
            "\$t = Order::withoutReissues(Order::where('store_id', 1))->sum('final_price');"),
            'the history predicate is not recognised');

        $this->assertFalse($this->carriesASalesPredicate(
            "\$label = 'call newSales() here'; \$t = Order::where('store_id', 1)->sum('final_price');"),
            'a mere MENTION of the predicate name satisfies the detector, so a comment or a string '
            . 'could mark an unguarded aggregation as guarded -- the census-reads-prose trap');

        /*
         * AXIS 2: THE DENOMINATOR SHAPE, which this detector was blind to until 2026-12-05 and
         * which cost a live money defect. A `->count()` names no money column, so the first two
         * assertions below are the ones that would have caught `Customer::Ordercount()`.
         */
        $this->assertTrue($this->matchesAnAggregationSite(
            'return $this->ownStoreOrders()->count();'),
            'an order COUNT over the shared resolver is not even seen by the census, so a '
            . 'narrowed numerator over an unnarrowed denominator passes -- the exact defect that '
            . 'halved every reissued customer\'s average order value');

        $this->assertFalse($this->carriesASalesPredicate(
            'return $this->ownStoreOrders()->count();'),
            'a bare count over the resolver reads as guarded');

        $this->assertTrue($this->carriesASalesPredicate(
            'return Order::withoutReissues($this->ownStoreOrders())->count();'),
            'the narrowed count is not recognised, so the fixed site would report as a gap');

        /* AND THE SECOND AXIS DOES NOT SWEEP IN EVERY COUNT IN THE APPLICATION, which is what
           keeps it a ratchet rather than a classification exercise. */
        $this->assertFalse($this->matchesAnAggregationSite(
            "\$n = Order::where('store_id', 1)->where('delivered_status', 1)->count();"),
            'an unrelated order count is now a census site, so this ratchet would demand a '
            . 'disposition for every delivered-status and is_guest split in the application');

        $this->assertFalse($this->matchesAnAggregationSite('    private function ownStoreOrders()'),
            'the resolver\'s own DECLARATION matches, so the census reports the definition of the '
            . 'method it tracks calls to as a site that must be narrowed -- a census satisfied by '
            . 'its own subject');
    }

    /** Does the census see this line at all? The question axis 2 exists to answer. */
    private function matchesAnAggregationSite(string $line): bool
    {
        return (bool) preg_match(self::AGGREGATES_ORDER_MONEY, $line);
    }

    /**
     * One of exactly two sanctioned predicates, matched as a CALL rather than as a name.
     *
     * `Order::withoutReissues(` and `->newSales()` / `Order::newSales()` are required with their
     * punctuation, so a string or an identifier that merely contains the word does not count.
     */
    private function carriesASalesPredicate(string $statement): bool
    {
        return preg_match(
            '/(?:Order::|->)(?:onlyNewSales|newSales)\s*\(\s*\)|Order::(?:onlyNewSales|withoutReissues)\s*\(\s*[^)\s\x27"]/',
            $statement
        ) === 1;
    }

    /**
     * The matched line, back to the previous statement boundary — the expression being aggregated.
     *
     * A boundary is a line whose stripped content ends in `;`, `{` or `}`. That is the shape every
     * one of these statements really has, and it is deliberately not a parser: a wrong boundary
     * makes the window LARGER, which can only make this census more forgiving, and the vacuity
     * case above is what stops "more forgiving" becoming "always true".
     *
     * @param  list<string>  $lines
     */
    private function statementAround(array $lines, int $index): string
    {
        $start = $index;

        for ($i = $index - 1; $i >= 0; $i--) {
            $trimmed = rtrim($lines[$i]);

            if ($trimmed === '' ) {
                continue;
            }

            if (preg_match('/[;{}]$/', $trimmed) === 1) {
                break;
            }

            $start = $i;
        }

        return implode("\n", array_slice($lines, $start, $index - $start + 1));
    }
}
