<?php

namespace Tests\Feature\Tenancy;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\Analytics\AnalyticsTenancyCensus;
use Tests\Support\Analytics\ReportSurfaceRawPredicateCensus;
use Tests\Support\StripsSourceComments;

/**
 * P05-19 — THE RAW HALF OF THE ANALYTICS SURFACES, AND THE REPORT DataTable NO CENSUS LOOKED AT.
 * =================================================================================================
 *
 * `AnalyticsEloquentTenancyCensusTest` answers P05-19's rule — a store predicate derived from the
 * principal — at ELOQUENT sites in the analytics and report controllers. Two things were left over,
 * and this file is both of them.
 *
 *   1. THE RAW STATEMENTS OF THE SAME FILES. That census's window is a text window around a
 *      `Model::call(` site, so a `DB::table()` statement is not one:
 *      `ThemeAnalyticController` contributes **zero** sites to it while its entire screen is raw.
 *      The other instrument, `RawQueryTenancyInventoryTest`, does read raw statements — and
 *      classifies by "whether the word `store_id` appears anywhere in" them, which it states as its
 *      own LIMIT 1 and which P05-19's row records costing a false acquittal (a visit-log read
 *      saying `whereNotNull('store_id')` and `pluck('store_id')`, filed as aware, filtering
 *      nothing).
 *   2. `app/DataTables/SalesDownloadableProductDataTable.php`.
 *      `ReportController::OrderDownlodableReport()` queries nothing: it type-hints that class,
 *      which holds the row set AND every cell. It is in neither census's population, which is the
 *      tenancy skill's §7 failure keyed on the CONTROLLER rather than on the handler.
 *
 * WHAT IT FOUND, stated here so this file cannot be read as a measurement that happened to come out
 * green. Three defect classes, all three in surfaces this workstream owns, all three repaired in
 * the same change, each with its own Feature test and its own killed mutant:
 *
 *   * 4 `principal_column` — `ThemeAnalyticController::index()`'s page-URL, device, browser and
 *     platform reads took the store from the principal's own `current_store` column while the gate
 *     used `getCurrentStore()`. Different values, and an empty column compiles to
 *     `store_id IS NULL`, which selects the platform's unattributed visit rows.
 *     (`ThemeAnalyticVisitPredicateTest`.)
 *   * 1 `current_store_helper` — the downloadable-sales report's row set, whose bare
 *     `getCurrentStore()` resolves the hard-coded literal 1 for a storeless platform operator.
 *     (`DownloadableReportTenantScopeTest`.)
 *   * 3 `none` — the same report's `product_json` id resolutions, which reached every tenant's
 *     catalogue and printed a foreign product's name and its downloadable-file path. (Same test.)
 *
 * Measured against the pre-repair tree: 41 sites, `principal` 5. At this head: 39 sites,
 * `principal` 11, and none of those three verdicts occurs at all.
 *
 * THE DISPOSITIONS ARE KEYED ON `<file>|<table>|<verdict>` WITH A COUNT, not on `file:line`.
 * CLAUDE.md §6b: four inventories in this repository are keyed on `file:line` and "ANY edit above
 * one breaks them" — measured twice in one session, a 25-line comment shifting three at once. Both
 * sibling censuses made the same call for the same reason. The line numbers are in the census object
 * for a reader who wants them.
 */
final class ReportSurfaceRawPredicateCensusTest extends SecurityTestCase
{
    use RefreshDatabase;
    use StripsSourceComments;

    /** The measured verdict totals. Each verdict is defined in the census class's docblock. */
    private const TOTALS = [
        'principal' => 11,
        /* 6 -> 7 [2026-12-07, `D-32` masked-secret read]: `GetStripePayment()` derives its
           `stripe_secret_set` boolean from a `\DB::table('settings')->where('store_id', $store->id)
           ->where('name', 'stripe_secret')` read, `$store` = `resolveOwnedStore($request->store_id)`
           behind `refuseUnlessMayAdministerStoreSettings()` -- the same ownership-check shape as the
           shetabit_visits reads. The paired StripePayment WRITER read (SecretSetting::resolve) was
           removed the same day when `GatewayCredentialWrite` became the sole credential writer, so
           the net move is +1. `none` did NOT move, which is the figure whose movement would be a
           finding. Dispositioned below. */
        'ownership_checked' => 7,
        /* 9 -> 10 [2026-12-05, lane P-MKT2 / `MKT-001` (d)]: the per-coupon redemption count,
           dispositioned below. `none` did NOT move, which is the figure whose movement would be a
           finding: the new site carries an explicit `orders.store_id` predicate. */
        /* 10 -> 11 [2026-12-06, `ANA-003`(b)]: `CustomReportRun::compute()`'s one
           `DB::table('orders')` statement, dispositioned below. `none` did NOT move, which is the
           figure whose movement would be a finding: the new site carries an explicit
           `orders.store_id` predicate as its first call. */
        'parameter' => 11,
        'stored_row' => 3,
        /* 10 -> 7 [2026-12-06, the money lane's gateway-settings slice]: THREE REMOVED, which is
           the only direction this verdict can move without being a finding. `Api\DashboardController`'s
           `CodPayment()`, `BankPayment()` and `StripePayment()` each ended in a raw
           `\DB::insert('insert into settings ... ON DUPLICATE KEY UPDATE ...')` and all three now
           go through `Setting::putForStore()`.

           WHY THEY WERE `none` IN THE FIRST PLACE, which is worth recording: each DID pass a store
           id -- as the third bound parameter inside the SQL STRING -- so the predicate existed and
           this census could not see it. A `none` verdict on a `DB::insert()` means "no predicate
           this instrument can read", and for a statement whose whole body is a string literal that
           is every predicate it has. The store id those three passed was `$request->store_id`
           (caller-supplied, which CLAUDE.md records as the cause of four separate defects);
           `putForStore()` is passed `$store->id`, the row `resolveOwnedStore()` authorised. So the
           removal is a real reduction in reach and not only in the count.

           7 -> 5 [2026-12-06, the money lane's `P04-P5-02` residual, same day]: THE LAST TWO,
           `EmailSetting()` and `LoyalitySetting()`, which the disposition below asked for in terms
           and which is now deleted because the sites are gone. Identical statement, identical
           remedy, and the same reason it was worth doing: the raw statement is MySQL-only, so no
           Feature test could reach either write, and behind it sat `mail_password` forced
           `required` (which is why the admin API serves the SMTP password back in plain text) and
           an omitted `reward_point` writing 0 over the merchant's points rate with a success
           message. Both are fixed and pinned by `MailAndLoyaltySettingsWriteTest`. `DB::insert`
           now appears in `Api\DashboardController` zero times. */
        /* 5 -> 6 [2026-12-14, `P04-P2-03` / `P4-F120`, lane h-analytics]: ONE ADDED, and it is the
           direction this verdict is not supposed to move, so the reason is given in full rather
           than by reference. `App\Support\Reports\AppliedCouponDiscountPerOrder::load()` reads
           `DB::table('order_coupon_details')->whereIn('order_id', $chunk)` for the merchant
           reports screen's `Coupon value applied` tile and its per-period series, which the owner's
           ruling moved off `orders.coupon_price` onto the server-calculated applied discount.

           THE PREDICATE IS THE `order_id` SET AND THERE IS NO OTHER ONE TO WRITE. This table has no
           `store_id` column -- measured, in
           `2024_02_07_090758_create_order_coupon_details_table.php`, and
           `CouponRedemption`'s own docblock records the same -- so a predicate on the table itself
           would not compile. The ids come from a collection the chart handler has already narrowed
           with `where('store_id', OperatorStoreSelection::reportStoreId())`, i.e. the tenancy is
           settled one link up, which is the shape `SalesDownloadableProductDataTable`'s own `none`
           disposition below argues for the product/variant pair.

           WHY NOT A JOIN ONTO `orders`, which is what the four `parameter` coupon sites do and
           would have scored `parameter` here: the caller needs the figure PER ORDER so it can be
           bucketed per day and per month for the chart beside the tile, and a joined window
           aggregate cannot be split back into those buckets. Dispositioned below, VOUCHED, with
           the cases that drive it. */
        'none' => 6,
    ];

    /* 39 -> 40 [2026-12-05, lane P-MKT2 / `MKT-001` (d)]: the per-coupon redemption count. This
       figure is the sum of TOTALS above and only follows it.
       40 -> 41 [2026-12-06, `ANA-003`(b)]: the custom-report query. Still DERIVED from TOTALS.
       41 -> 36 [2026-12-06, the money lane's gateway-settings slice + its `P04-P5-02` residual]:
       FIVE `DB::insert` settings writers in `Api\DashboardController` (`CodPayment`, `BankPayment`,
       `StripePayment`, then `EmailSetting` and `LoyalitySetting`) became `Setting::putForStore()`
       and LEFT the population, so `none` fell 10 -> 5. DERIVED from TOTALS, never reconciled on its
       own.
       INTEGRATION 2026-12-06 (lane p-d-money into the integration branch): the `ANA-003`(b) +1 and
       the money lane's -5 are BOTH present on the merged tree; this figure was RE-MEASURED there by
       `test_the_verdict_totals_are_exactly_these`, not summed.
       36 -> 37 [2026-12-07, `D-32` masked-secret read]: `GetStripePayment()`'s `stripe_secret_set`
       read is a new `ownership_checked` site, dispositioned above. DERIVED from TOTALS.
       37 -> 38 [2026-12-14, `P04-P2-03` / `P4-F120`]: `AppliedCouponDiscountPerOrder`'s
       per-order read is a new `none` site, dispositioned above and below. DERIVED from TOTALS. */
    private const TOTAL_SITES = 38;

    /**
     * EVERY SITE SHAPE THAT IS NOT `principal`, WITH ITS COUNT AND ITS REASON.
     *
     * A reason beginning "NOT VOUCHED FOR" is an honest declaration that this slice did not
     * establish the site's safety; the count is published so nothing is hidden.
     */
    private const DISPOSITIONS = [
        'app/DataTables/SalesDownloadableProductDataTable.php|ProductVariant::where|none' => [1,
            'DELIBERATE, and the alternative is worse. The variant is bound to the PRODUCT '
            . '(`where(product_id, $product->id)`) and the product is bound to the report store, so '
            . 'the tenancy is settled one link up. `product_variants.store_id` is NULLABLE — the '
            . '2024-01-01 migration declares it so — and a `store_id` predicate here would silently '
            . 'drop every legitimate variant whose column was never filled. Same choice, same two '
            . 'tables, as `Api\DashboardController::createOrderViaApi()`, which records it in a '
            . 'comment of its own.'],

        /* THE `DashboardController|DB::insert|none` ENTRY IS GONE, IN TWO STEPS ON ONE DAY, AND
           THE DELETION IS THE RECORD. It stood at 5 and carried a ROBUSTNESS LEAD: five settings
           writers ran a raw `insert ... ON DUPLICATE KEY UPDATE` that re-read `$request->store_id`
           instead of the `$store->id` their own `resolveOwnedStore()` had just authorised. The
           lead said the two cannot disagree inside one request, so it was not a live defect, and
           that the resolved row would make the tenancy structural rather than incidental.

           The money lane's gateway-settings slice took it up for `CodPayment()`, `BankPayment()`
           and `StripePayment()` (5 -> 2), and its `P04-P5-02` residual for `EmailSetting()` and
           `LoyalitySetting()` (2 -> 0). All five now call `Setting::putForStore()` with the
           resolved id. CLAUDE.md requires a disposition to be DELETED once resolved rather than
           left to outlive the thing it was written for, which the set comparison below enforces in
           both directions -- so this comment, and not an entry, is what remains. */

        'app/Http/Controllers/Api/DashboardController.php|categories|stored_row' => [1,
            'the CATEGORY OWN store, which is the correct predicate and not a weaker one: '
            . '`where(parent_id, $Category->id)->where(store_id, $Category->store_id)`. Its own '
            . 'comment records why asking the ATTACKER store whether the victim category has '
            . 'children was the bug P1-INV-08 fixed on the web twin.'],

        'app/Http/Controllers/Api/DashboardController.php|personal_access_tokens|none' => [2,
            'no tenant question exists. The logout handler reads and deletes the token the CALLER '
            . 'presented, identified by the id half of the bearer string and admitted only after '
            . '`hash_equals($token->token, hash(sha256, $tokenValue))`. `personal_access_tokens` '
            . 'carries no store column; the control is the secret, and it is verified before the '
            . 'delete.'],

        'app/Http/Controllers/Api/DashboardController.php|products|none' => [1,
            'NOT VOUCHED FOR, and it is a REFUSAL-DIRECTION lead rather than a disclosure. '
            . '`DeleteCategory` counts the products in a category with '
            . '`DB::table(products)->where(category_id, $Category->id)->count()` and no store '
            . 'predicate, immediately after the sibling child-category count that DOES carry one. '
            . '`products` is read by every tenant alike, so another tenant product pointing at this '
            . 'category id inflates the count — which REFUSES the owner delete and returns the '
            . 'inflated number in the message, an existence-and-count oracle over a foreign '
            . 'catalogue. Low severity and fail-closed. Reported rather than changed: this file is '
            . 'another workstream and the surrounding block is a live D13 change. '
            . '** AND DO NOT "FIX" IT BY ADDING THE STORE PREDICATE. ** Raised by the independent '
            . 'review of this slice and verified against the migration: '
            . '`products.category_id` carries `->onDelete(cascade)` against `categories.id` '
            . '(`create_products_table`), so SCOPING THIS COUNT WOULD CONVERT A REFUSAL INTO A '
            . 'CROSS-TENANT DESTRUCTIVE WRITE — a foreign product sitting on this category id '
            . 'would stop inflating the count, the delete would proceed, and the database would '
            . 'cascade it away silently. The unscoped count is the only thing standing between '
            . '`$Category->delete()` and another tenant catalogue. The oracle is the PRICE of that '
            . 'protection, not an oversight, and whoever closes the oracle must close the cascade '
            . 'first.'],

        'app/Http/Controllers/Api/DashboardController.php|settings|ownership_checked' => [1,
            'the `D-32` masked-secret flag. `GetStripePayment()` reads '
            . '`\DB::table(settings)->where(store_id, $store->id)->where(name, stripe_secret)'
            . '->orderByDesc(id)->value(value)` ONLY to report whether a secret is stored, never '
            . 'its value (the value is masked to the empty string). `$store` is '
            . '`resolveOwnedStore($request->store_id)`, which confines a requested id to the caller '
            . 'own tenant root and refuses a platform-rooted user, and the handler is gated by '
            . '`refuseUnlessMayAdministerStoreSettings()` first -- the same ownership-check shape as '
            . 'the shetabit_visits analytics reads below. The store_id is the authorised row, never '
            . 'raw request input.'],

        'app/Http/Controllers/Api/DashboardController.php|shetabit_visits|ownership_checked' => [6,
            'the admin API store-analytics endpoint. `$store` is '
            . '`resolveOwnedStore($request->store_id)`, which confines a requested id to the '
            . 'caller own tenant root (and refuses a user rooted at the platform, P1-SEC-66). The '
            . 'thirty-query loop is additionally skipped for a principal without '
            . '`Manage Store Analytics` / `Manage Dashboard`.'],

        'app/Http/Controllers/Api/DashboardController.php|shetabit_visits|stored_row' => [2,
            'the merchant dashboard page-view series. `$store` is '
            . '`Store::find($user->current_store)`, so the value is the principal own column rather '
            . 'than a resolver — hence `stored_row` and not `principal`. A HYPOTHESIS THAT THIS WAS '
            . 'THE ThemeAnalyticController DEFECT AGAIN WAS REFUTED BY READING: an empty column '
            . 'would make `$store` null and `$store->id` null, which is the `IS NULL` shape — but '
            . '`dashboard()` carries `if (! $store) { return $this->error(...); }` before these '
            . 'lines, added for exactly that reason and recorded in its own comment, so the null '
            . 'path returns before any read. Stated because the guess was wrong and a reader '
            . 'checking this row should not have to re-derive that.'],

        'app/Http/Controllers/Api/DashboardController.php|theme_customizes|parameter' => [1,
            '`extractSocialMediaLinks($storeId, $themeId)` is a private helper; the predicate is '
            . 'its first parameter. NOT VOUCHED FOR as to its callers: tracing a value in through a '
            . 'method parameter is LIMIT 3 of this census, and the storefront-information endpoint '
            . 'that calls it belongs to another workstream.'],

        'app/Http/Controllers/HomeController.php|DB::table|none' => [1,
            'not a tenant read. `DB::table($table)->exists()` is the landing-page seeder emptiness '
            . 'check, run once against a table named by a constant and guarded by '
            . '`Schema::hasTable()` on the line above. There is no principal and no id.'],

        'app/Http/Controllers/ThemeAnalyticController.php|shetabit_visits|parameter' => [2,
            '`getStoreOrderChart()` receives the store id as its fourth parameter and both of its '
            . 'reads carry it. VOUCHED FOR BY EXECUTION rather than by reading, which is what makes '
            . 'this a `parameter` that is nevertheless settled: the one call site passes the '
            . 'repaired expression, and `ThemeAnalyticVisitPredicateTest::'
            . 'test_the_chart_counts_only_the_resolved_stores_visits` drives the method directly '
            . 'against a three-row fixture in both directions — the store own row is counted, two '
            . 'unattributed rows are not, and `NO_STORE` counts zero. Deleting either read '
            . 'predicate reddens it (measured).'],

        'app/Support/Metrics/CouponRedemptionCoverage.php|orders|parameter' => [1,
            'the metric layer entry parameter. `Metric` subclasses take a `MetricScope`, which has '
            . 'a private constructor, no every-tenant factory and throws on an empty list; the '
            . 'whole layer is driven against a two-store fixture by '
            . '`MetricLayerTest::test_every_metric_refuses_to_read_another_tenant`.'],

        'app/Support/Metrics/CouponRedemptionsByCoupon.php|order_coupon_details|parameter' => [1,
            '`MKT-001` (d), the per-coupon redemption count, and the same metric-layer entry '
            . 'parameter as `CouponRedemptionCoverage` above -- it reuses that class for its '
            . 'coverage. THE ENTRY POINT IS `order_coupon_details` RATHER THAN `orders` ONLY '
            . 'BECAUSE OF JOIN ORDER: that table has no `store_id` column of its own (measured), '
            . 'so the predicate is `orders.store_id` on the joined side, which is the only one '
            . 'available. `forStore()` returns an empty tally for a non-positive id rather than '
            . 'running the query, and both callers derive the id from `getCurrentStore()`. Driven '
            . 'in both directions by '
            . '`CouponRedemptionsByCouponTest::test_it_counts_only_this_store` and '
            . '`CouponListShowsRedemptionsTest::test_the_count_is_this_stores_own`, which seed a '
            . 'neighbouring store\'s orders naming this store\'s coupon id; deleting the predicate '
            . 'reddens both (measured by '
            . '`tests/Support/bin/mutate-mkt001-bd-reverse-link-and-redemptions.py`).'],

        'app/Support/Metrics/LedgerCoverage.php|orders|parameter' => [1,
            'the same metric-layer entry parameter and the same MetricLayerTest coverage.'],

        'app/Support/Metrics/WalletEntitlementFigure.php|store_wallets|parameter' => [1,
            'the same metric-layer entry parameter and the same MetricLayerTest coverage.'],

        'app/Support/Reports/AppliedCouponDiscountPerOrder.php|order_coupon_details|none' => [1,
            '`P04-P2-03` / `P4-F120`. The report screens\' per-order read of the authoritative '
            . 'applied coupon discount, after the owner ruled that actual server-calculated '
            . 'monetary discounts are authoritative across reports. `none` IS THE ONLY VERDICT '
            . 'AVAILABLE AND IS NOT A GAP: `order_coupon_details` has no `store_id` column '
            . '(measured in its own migration; `CouponRedemption` records it too), so there is no '
            . 'predicate on the table for this instrument -- or any other -- to read. The tenancy '
            . 'is settled one link up, exactly as `SalesDownloadableProductDataTable`\'s variant '
            . 'read argues above: the `order_id` set is `prime()`d from a collection the chart '
            . 'handler built with `where(\'store_id\', OperatorStoreSelection::reportStoreId())`, '
            . 'and `of()`\'s single-id fallback can only ask about an id a caller already holds. A '
            . 'JOIN ONTO `orders` WOULD HAVE SCORED `parameter` AND WAS REFUSED ON THE MERITS: the '
            . 'tile and the per-day chart series are built from the SAME per-order figure, so a '
            . 'windowed join aggregate cannot serve them -- and re-pointing the tile without the '
            . 'series is the "money in the tile that no bar accounted for" defect '
            . '`order_reports_chart()`\'s docblock records having already fixed once. VOUCHED FOR '
            . 'BY CASES: `CouponValueAppliedDivergenceRecordTest` drives the tile, the series and '
            . 'the `/analytics` figure over HTTP on one fixture and asserts all three agree, and '
            . '`OrderReportChartsCurrencyTest` seeds a second store as a decoy on every period arm '
            . 'of both handlers -- a figure reaching another tenant\'s redemption rows would print '
            . 'the decoy\'s money and redden both.'],

        'app/Support/Reports/CustomReportRun.php|orders|parameter' => [1,
            '`ANA-003`(b). `DB::table(\'orders\')->where(\'orders.store_id\', $storeId)` -- the '
            . 'predicate is the FIRST call on the statement, on the same line as the table, so it '
            . 'cannot drift away from it. `$storeId` is `compute()`\'s own argument and has exactly '
            . 'two callers, both read: `MerchantAnalyticsController` passes `resolveStore()`\'s id '
            . '(derived from `getCurrentStore()`, refusing a non-positive one, so an operator with '
            . 'no store selected is refused rather than served store 1 -- `GAP-223(b)`), and '
            . '`ScheduledReportRunner::send()` passes the SCHEDULE ROW\'s own `store_id`, which '
            . 'matters because there is no principal at all on that path and `null_tenant => open` '
            . 'would add nothing. VOUCHED FOR BY CASES, not by reading: a posted `store_id` is '
            . 'asserted to change nothing, a second store\'s 5,000.00 order is asserted absent from '
            . 'this store\'s figures, and two stores holding DIFFERENT reports under the SAME NAME '
            . 'are asserted to receive their own files -- the fixture a lookup by name alone passes '
            . 'only by luck. Deleting the predicate reddens '
            . '`CustomReportArithmeticTest::test_another_tenants_orders_are_not_in_this_stores_report`.'],

        'app/Support/Reports/DimensionPeriodRevenue.php|products|parameter' => [1,
            '`forOrders(int $storeId, …)` takes the store id as a REQUIRED typed first parameter '
            . 'and every call site in `ReportController` passes '
            . '`(int) OperatorStoreSelection::reportStoreId()`. Asserted by '
            . '`test_every_report_dimension_call_passes_the_report_store_id` below, so the claim is '
            . 'measured rather than quoted.'],

        'app/Support/Reports/TopSellersByOrderCount.php|DB::table|parameter' => [1,
            'the label lookup, whose TABLE is a variable — the shape `RawQueryTenancyInventoryTest` '
            . 'records as unattributable in its LIMIT 2. READ: `$table` is one limb of a two-way '
            . 'ternary on the `$dimension` argument — `product_brands` or `categories`, both '
            . 'literals, never a request value — and the statement carries '
            . '`where(store_id, $storeId)`. `compute()` refuses a non-numeric or non-positive '
            . 'store id before either read, which is why there is no `IS NULL` limb here.'],

        'app/Support/Reports/TopSellersByOrderCount.php|products|parameter' => [1,
            'the dimension lookup in the same method, same parameter, same refusal.'],
    ];

    private function census(): ReportSurfaceRawPredicateCensus
    {
        return new ReportSurfaceRawPredicateCensus(base_path());
    }

    // -----------------------------------------------------------------------------------------
    // PREMISES
    // -----------------------------------------------------------------------------------------

    /**
     * THE CENSUS READS THE TREE AND FINDS THE SHAPES IT CLAIMS TO. The tenancy skill's §7: "Add a
     * reachability assertion, so a rename cannot make the scan pass vacuously." A census whose
     * pattern stops matching reads exactly like one that looked and found nothing.
     */
    public function test_premise_the_census_reads_the_tree_and_finds_the_known_shapes(): void
    {
        $census = $this->census();

        $this->assertNotSame([], $census->files(), 'the census read no files at all');

        foreach ($census->files() as $relative) {
            $this->assertFileExists(base_path($relative));
        }

        $tables = [];

        foreach ($census->sites() as $site) {
            $tables[$site['table']] = true;
        }

        /* Four shapes this repository really writes: a literal-table raw read, a variable-table raw
           read, a DataTable's injected builder, and a static model read in a DataTable formatter. */
        foreach (['shetabit_visits', 'orders', 'newQuery', 'Product::where'] as $shape) {
            $this->assertArrayHasKey($shape, $tables, sprintf(
                'the census no longer finds any `%s` site, so its pattern has stopped matching the '
                . 'code rather than the code having stopped doing it',
                $shape
            ));
        }
    }

    /**
     * COMMENTS CANNOT SATISFY OR BREAK IT, AND THAT IS NOT HYPOTHETICAL HERE: the docblock written
     * for the `ThemeAnalyticController` repair quotes the defective expression verbatim, so an
     * unstripped census would report four repaired sites as still defective.
     */
    public function test_premise_comments_are_stripped_and_code_is_not(): void
    {
        $census = $this->census();
        $relative = 'app/Http/Controllers/ThemeAnalyticController.php';

        $raw = (string) file_get_contents(base_path($relative));
        $code = $census->codeOnly($relative);

        $this->assertLessThan(strlen($raw), strlen($code),
            'the stripper removed nothing from a file full of docblocks, so prose is being counted '
            . 'as code');

        $this->assertStringContainsString('$user->current_store', $raw,
            'the repair docblock no longer quotes the defective expression, so this premise is '
            . 'measuring nothing. Keep the quotation or delete this assertion.');

        $this->assertStringNotContainsString('$user->current_store', $code,
            'the defective expression survives in CODE after stripping. Either the repair was '
            . 'reverted, or the stripper is not removing comments.');

        /* AND IT DID NOT EAT THE CODE, which is the opposite failure and the dangerous one. */
        $this->assertStringContainsString("DB::table('shetabit_visits')", $code,
            'the stripper removed real code, so every verdict in this file is unsafe');

        $this->assertSame(substr_count($raw, "\n"), substr_count($code, "\n"),
            'the stripped source has a different number of lines, so every line number this census '
            . 'reports points at the wrong statement');

        /* ONE STRIPPER, TWO IMPLEMENTATIONS: the census owns its own so it needs no booted
           application, and this is what stops the two drifting. */
        $this->assertSame(
            $this->sourceWithoutComments($relative),
            $code,
            'the census stripper and Tests\Support\StripsSourceComments disagree about the code of '
            . 'the same file. One of them is wrong and every verdict here rests on the census one.'
        );
    }

    /**
     * THE PATTERN SEES EVERY PREDICATE SPELLING AND REFUSES THE THINGS THAT ONLY LOOK LIKE ONE —
     * a self-test, because the premise above could also pass against something looser.
     *
     * The refusals are the half that does the work here. `whereNotNull('store_id')` and
     * `pluck('store_id')` both contain the word and neither is a predicate: that is the exact pair
     * `P05-19`'s row records the raw inventory mis-filing as tenant-aware on a visit-log read that
     * filtered nothing. A census that matched them would acquit the same site for the same reason.
     *
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('predicateSpellings')]
    public function test_the_predicate_pattern_sees_and_refuses_exactly_these(string $statement, bool $isPredicate): void
    {
        $sites = $this->sitesOf("\$x = DB::table('orders')" . $statement . '->get();');

        $this->assertCount(1, $sites, 'the census did not see the statement at all: ' . $statement);

        if ($isPredicate) {
            $this->assertSame('principal', $sites[0]['verdict'], sprintf(
                "The census does not read `%s` as a store predicate, so every statement written\n"
                . 'that way reads as carrying none and the totals are a lower bound by an unknown '
                . 'amount.',
                $statement
            ));

            return;
        }

        $this->assertSame('none', $sites[0]['verdict'], sprintf(
            "The census reads `%s` as a store predicate. It is not one — which is how the raw\n"
            . "inventory came to file a visit-log read as tenant-aware while it filtered nothing.\n"
            . 'A false acquittal here is worse than a false accusation.',
            $statement
        ));
    }

    /** @return array<string, array{string, bool}> */
    public static function predicateSpellings(): array
    {
        $safe = '\App\Support\Tenancy\OperatorStoreSelection::reportStoreId()';

        return [
            'where' => ["->where('store_id', {$safe})", true],
            /* The metric layer's real spelling. An ARRAY LITERAL of safe calls
               (`whereIn('store_id', [reportStoreId()])`) classifies `unknown` instead — measured —
               and that is the inversion working rather than failing: the brackets are a spelling
               nobody in this tree writes, so it arrives to be read by hand rather than acquitted. */
            'whereIn, as the metric layer writes it' => ["->whereIn('orders.store_id', \$scope->storeIds())", true],
            'orWhere' => ["->orWhere('store_id', {$safe})", true],
            'where with an operator argument' => ["->where('products.store_id', '=', {$safe})", true],
            'whereNotNull — the word, not a predicate' => ["->whereNotNull('store_id')", false],
            'pluck — the word, not a predicate' => ["->whereNotNull('store_id')->addSelect('store_id')", false],
            'whereRaw — a limit this census states rather than guesses at' => ["->whereRaw('store_id = ?', [{$safe}])", false],
            'a join ON between two store columns — a whereColumn, not a tenant' => ["->join('x', 'orders.store_id', '=', 'x.store_id')", false],
        ];
    }

    /**
     * The sites the census finds in one string of source, through the census's own code path.
     *
     * @return list<array<string, mixed>>
     */
    private function sitesOf(string $source): array
    {
        $directory = sys_get_temp_dir() . '/rsrpc' . bin2hex(random_bytes(6));
        mkdir($directory);
        $file = $directory . '/probe.php';
        file_put_contents($file, "<?php\nfunction probe() {\n" . $source . "\n}\n");

        try {
            return (new ReportSurfaceRawPredicateCensus($directory))->sitesIn('probe.php');
        } finally {
            @unlink($file);
            @rmdir($directory);
        }
    }

    /**
     * THE SAFE SET IS A CLOSED LIST, AND IT MUST NOT QUIETLY GAIN A MEMBER.
     *
     * CLAUDE.md §3: a census that hunts for the dangerous spelling is always short by the one
     * nobody thought of, so this one enumerates the SAFE expressions and calls everything else
     * dangerous. That inversion only holds while the safe list stays small and deliberate — adding
     * `getCurrentStore()` to it would re-acquit the exact site this slice repaired.
     */
    public function test_the_safe_expression_list_is_the_declared_one(): void
    {
        $this->assertSame([
            'App\Support\Tenancy\OperatorStoreSelection::reportStoreId()',
            'OperatorStoreSelection::reportStoreId()',
            '$scope->storeIds()',
            '$this->scope->storeIds()',
            '$this->reportStoreId()',
        ], ReportSurfaceRawPredicateCensus::PRINCIPAL_EXPRESSIONS,
            "The safe-expression list moved. It is the whole basis of every `principal` verdict\n"
            . "here, and the census is inverted on purpose: anything NOT on this list is dangerous\n"
            . "by default. Adding an expression is a security decision, not a convenience — adding\n"
            . "`getCurrentStore()` would re-acquit the downloadable report's storeless-operator\n"
            . 'defect, which is the one this slice found.');

        $this->assertSame('getCurrentStore()', ReportSurfaceRawPredicateCensus::CURRENT_STORE_HELPER,
            'the helper that is principal-derived but NOT safe on a report surface is no longer '
            . 'named, so no site carrying it would be flagged');
    }

    /**
     * THE FILE-LOCAL HELPER IN THE SAFE LIST IS SAFE BECAUSE THIS READS ITS BODY.
     *
     * `$this->reportStoreId()` is on the safe list, which is a claim about a method the census does
     * not open. Without this test that entry would be a docblock standing in for evidence — the
     * failure CLAUDE.md names repeatedly.
     */
    public function test_the_file_local_helper_really_returns_the_safe_expression(): void
    {
        $relative = 'app/DataTables/SalesDownloadableProductDataTable.php';
        $code = (string) preg_replace('/\s+/', ' ', $this->census()->codeOnly($relative));

        /*
         * THE BODY, EXACTLY. The `??=` is the per-draw memo: both cell formatters read this helper
         * once per `product_json` line, and for a merchant whose `current_store` column is empty
         * `getCurrentStore()` runs a `Store` lookup -- unmemoised it would be an N+1 over the page,
         * on precisely the principal this slice is about. A memo cannot change the value, because
         * the principal cannot change inside one request.
         */
        $this->assertStringContainsString(
            'private function reportStoreId(): int { return $this->reportStoreId ??= '
            . '\App\Support\Tenancy\OperatorStoreSelection::reportStoreId(); }',
            $code,
            'SalesDownloadableProductDataTable::reportStoreId() no longer resolves through '
            . 'OperatorStoreSelection::reportStoreId(). Every `principal` verdict in that file '
            . 'rests on it, so the safe-list entry `$this->reportStoreId()` is now a false '
            . 'statement.'
        );

        /*
         * AND THE FILE RESOLVES A STORE NO OTHER WAY — the half that stops a second expression
         * appearing beside the first. ZERO, not one: the helper delegates to
         * `OperatorStoreSelection::reportStoreId()`, which resolves `getCurrentStore()` itself and
         * refuses the storeless operator before doing so. A `getCurrentStore()` anywhere in this
         * file would be the defect returning — it is what both halves of this report used to say.
         */
        $this->assertSame(
            0,
            substr_count($code, 'getCurrentStore()'),
            'the downloadable report resolves a store with a bare getCurrentStore() again. That is '
            . 'the expression whose hard-coded literal 1 served store 1\'s report to a storeless '
            . 'platform operator; reportStoreId() exists so the row set, the join and both cell '
            . 'formatters cannot disagree about whose report this is.'
        );
    }

    /**
     * `app/DataTables/` IS NOT GLOBBED, SO THE CHOICE OF ONE FILE IS MEASURED.
     *
     * The census reads exactly one DataTable, on the stated grounds that it is the only one whose
     * reads are the report subject. That is a claim about 43 other classes, so it is checked: a
     * repository-wide search for the open shape — a bare `::find(` or `::where('id', …)` on a model
     * that adds no predicate for any principal — must find them only in the censused file and in
     * the one declared exception.
     */
    public function test_no_other_datatable_resolves_an_unscoped_model_by_bare_id(): void
    {
        $found = [];

        foreach ((array) glob(base_path('app/DataTables/*.php')) as $path) {
            $relative = ltrim(str_replace(base_path(), '', (string) $path), '/');
            $code = $this->sourceWithoutComments($relative);

            if (preg_match_all(
                '/(?<![\w\\\\$>])(Product|ProductVariant|Order|Category|ProductBrand|Store|User|Wishlist|Testimonial|ProductImage|DeliveryAddress)::(?:find|findOrFail)\s*\(|'
                . '(?<![\w\\\\$>])(Product|ProductVariant|Order|Category|ProductBrand|Store|User|Wishlist|Testimonial|ProductImage|DeliveryAddress)::where\s*\(\s*[\'"]id[\'"]/',
                $code,
                $matches
            )) {
                $found[$relative] = count($matches[0]);
            }
        }

        ksort($found);

        /*
         * THIS IS A POPULATION CHECK, NOT A VERDICT. The pattern is deliberately coarse — it flags
         * a `::find(` or a `::where('id', …)` on an unscoped model whether or not a store predicate
         * follows — because its question is "which DataTables resolve such a model by id at all",
         * which is how the file below came to be censused. Whether each site is SCOPED is the
         * census's own job, and `test_the_verdict_totals_are_exactly_these` answers it.
         */
        $this->assertSame([
            /* Not a report surface, so not censused: the platform operator's plan-order (billing)
               list. `User::find($order->user_id)` is the SUBSCRIBER of a plan order, on an
               operator-only screen whose subject is every tenant, so there is no tenant to confine
               it to. */
            'app/DataTables/PlanOrderDataTable.php' => 1,
            /* The report DataTable this census reads. TWO sites, both inside the private resolvers
               that bind a `product_json` line to the report's store — it was FOUR before the
               repair: two bare `Product::find()` / `ProductVariant::find()` in `product_name` and
               the `::where('id', …)` spelling of the same pair in `attachment`. */
            'app/DataTables/SalesDownloadableProductDataTable.php' => 2,
        ], $found,
            "A DataTable resolves an unscoped model by a bare id, and this census does not read it.\n"
            . "Those models add NO predicate for any principal — `Product` and `Category` register\n"
            . "`StoreScope` but are absent from `config/tenancy.php`'s `scoped_models`, so\n"
            . "`isActiveFor()` short-circuits; `ProductVariant` registers nothing — so such a read\n"
            . "reaches every tenant's rows. If the new site is a REPORT surface, add its file to\n"
            . "`ReportSurfaceRawPredicateCensus::FILES` and disposition its sites. If it is not,\n"
            . 'add it here with the reason, as the billing list is.');
    }

    /**
     * THE DISPOSITION THAT RESTS ON A CLAIM ABOUT ANOTHER FILE, MEASURED RATHER THAN QUOTED.
     *
     * `DimensionPeriodRevenue`'s reads are dispositioned "every call site passes
     * `OperatorStoreSelection::reportStoreId()`". That is a sentence about `ReportController`, and
     * CLAUDE.md's standing warning is that a docblock is evidence somebody understood something,
     * not evidence it is still true.
     */
    public function test_every_report_dimension_call_passes_the_report_store_id(): void
    {
        $code = (string) preg_replace('/\s+/', ' ', $this->sourceWithoutComments('app/Http/Controllers/ReportController.php'));

        $calls = [];
        preg_match_all('/DimensionPeriodRevenue::forOrders\(\s*([^,]+),/', $code, $calls);

        $this->assertGreaterThanOrEqual(10, count($calls[1]), sprintf(
            'Only %d calls to DimensionPeriodRevenue::forOrders() were found. The product, category '
            . 'and brand report handlers make one per period arm; far fewer means the pattern has '
            . 'stopped matching and this test covers nothing.',
            count($calls[1])
        ));

        foreach ($calls[1] as $argument) {
            $this->assertMatchesRegularExpression(
                '/^(?:\(int\)\s*)?(?:\\\\?App\\\\Support\\\\Tenancy\\\\)?(?:OperatorStoreSelection::reportStoreId\(\)|\$reportStoreId)$/',
                trim($argument),
                sprintf(
                    "A report chart passes `%s` as the store id of its revenue series. Every arm\n"
                    . "must pass `OperatorStoreSelection::reportStoreId()` (or the local it is bound\n"
                    . "to): a bare `getCurrentStore()` resolves the hard-coded literal 1 for a\n"
                    . 'storeless platform operator, which is what the owner direction of 2026-11-21 '
                    . 'forbids.',
                    trim($argument)
                )
            );
        }
    }

    /**
     * THE TWO CENSUSES READ THE SAME CONTROLLERS, so neither can quietly shrink its population
     * while the other claims the surface is covered.
     */
    public function test_the_two_censuses_share_the_controller_population(): void
    {
        foreach (AnalyticsTenancyCensus::FILES as $relative) {
            if (! str_contains($relative, '/Controllers/')) {
                continue;
            }

            $this->assertContains($relative, ReportSurfaceRawPredicateCensus::FILES, sprintf(
                '%s is in the Eloquent census and not in this one, so its raw statements are '
                . 'measured by nothing but the word-matching inventory.',
                $relative
            ));
        }

        $this->assertSame(
            AnalyticsTenancyCensus::DIRECTORIES,
            ReportSurfaceRawPredicateCensus::DIRECTORIES,
            'the two censuses no longer read the same producer directories, so one surface is '
            . 'measured for its Eloquent reads and not for its raw ones, or the other way round'
        );
    }

    // -----------------------------------------------------------------------------------------
    // THE MEASUREMENT
    // -----------------------------------------------------------------------------------------

    public function test_the_verdict_totals_are_exactly_these(): void
    {
        $counts = [];

        foreach ($this->census()->sites() as $site) {
            $counts[$site['verdict']] = ($counts[$site['verdict']] ?? 0) + 1;
        }

        ksort($counts);
        $expected = self::TOTALS;
        ksort($expected);

        $this->assertSame($expected, $counts,
            "The report-surface raw predicate census moved. This is a ratchet, not a nuisance.\n\n"
            . "A new `none` is a raw analytics statement with no store predicate at all; nothing in\n"
            . "Laravel can add one for it, because `DB::table()` never consults `StoreScope`.\n"
            . "A new `request` is a predicate built from caller-supplied input, which CLAUDE.md\n"
            . "records producing four separate defects and which is not a tenant check.\n"
            . "A new `principal_column` is a store id read off the principal's own `current_store`\n"
            . "column: when that column is empty the predicate becomes `store_id IS NULL`, which\n"
            . "selects rows belonging to nobody rather than nothing.\n"
            . "A new `current_store_helper` is a bare `getCurrentStore()`, whose literal 1 serves\n"
            . "store 1's data to a storeless platform operator.\n"
            . "A new `unknown` is an expression nobody has classified — which is the point of\n"
            . "enumerating the SAFE set: an unthought-of spelling arrives here instead of passing.\n\n"
            . "Read the site, then update these figures AND the disposition for the shape that\n"
            . "moved, with the reason, in the same change.\n");

        $this->assertSame(self::TOTAL_SITES, array_sum($counts));
    }

    /**
     * THE DISPOSITION TABLE, ASSERTED IN BOTH DIRECTIONS. An undispositioned shape fails this, and a
     * disposition for a shape that no longer exists fails it too — which is the half that keeps the
     * table honest as the code moves.
     */
    public function test_every_non_principal_site_shape_is_dispositioned_with_its_count(): void
    {
        $measured = [];

        foreach ($this->census()->sites() as $site) {
            if ($site['verdict'] === 'principal') {
                continue;
            }

            $key = $site['file'] . '|' . $site['table'] . '|' . $site['verdict'];
            $measured[$key] = ($measured[$key] ?? 0) + 1;
        }

        $declared = [];

        foreach (self::DISPOSITIONS as $key => [$count, $reason]) {
            $this->assertNotSame('', trim($reason), $key . ' is declared with no reason at all');
            $declared[$key] = $count;
        }

        ksort($measured);
        ksort($declared);

        $this->assertSame($declared, $measured,
            "The census and its dispositions disagree.\n\n"
            . "A key in the MEASURED side and absent from DISPOSITIONS is a read in an analytics or\n"
            . "report surface that nobody has said anything about. A key in DISPOSITIONS and absent\n"
            . "from the measurement is a reason outliving the thing it was written for, which is\n"
            . "how a security assertion becomes decoration. Either way the fix is to read the site,\n"
            . "not to adjust the number.\n");
    }

    /**
     * AND THE REASONS SAY WHAT KIND OF STATEMENT THEY ARE, so a declared open question is countable
     * apart from an established safety.
     */
    public function test_the_declared_but_unvouched_sites_are_counted_separately(): void
    {
        $vouched = 0;
        $declared = 0;

        foreach (self::DISPOSITIONS as [$count, $reason]) {
            if (str_contains($reason, 'NOT VOUCHED FOR')) {
                $declared += $count;

                continue;
            }

            $vouched += $count;
        }

        /*
         * 26 VOUCHED, 2 DECLARED-BUT-UNVOUCHED, 28 non-principal sites in all. Both are exact and
         * both are published. The two unvouched are the only sites in this census's population that
         * this slice did not establish: the category-delete product count and the social-links
         * helper's parameter, both in `Api\DashboardController` and both named in the report.
         */
        /* 26 -> 27 [2026-12-05, lane P-MKT2 / `MKT-001` (d)]: the redemption count is VOUCHED FOR --
           its disposition names two cases that drive it against a second store's rows, and a
           mutation harness that reddens both when the predicate is deleted. The unvouched figure
           stays at 2, which is the one that must not grow.
           27 -> 28 [2026-12-06, `ANA-003`(b)]: the custom-report query is VOUCHED FOR -- its
           disposition names three cases that drive it against a second store's rows, including two
           stores holding different reports under one name, and both of the `$storeId` callers were
           read rather than assumed.
           28 -> 23 [2026-12-06, the money lane's gateway-settings slice + its `P04-P5-02` residual]:
           FIVE vouched `DB::insert` settings sites LEFT the population when the five writers became
           `Setting::putForStore()` (`CodPayment`, `BankPayment`, `StripePayment`, `EmailSetting`,
           `LoyalitySetting`). A vouched site that LEAVES is a reduction in raw reach; the unvouched
           figure is still 2 -- neither of the two is in that `DB::insert` group -- so the half that
           must not grow did not.
           INTEGRATION 2026-12-06 (lane p-d-money): the `ANA-003`(b) +1 and the money lane's -5 are
           both present on the merged tree; RE-MEASURED there, not summed.
           23 -> 24 [2026-12-07, `D-32`]: `GetStripePayment()`'s `stripe_secret_set` ownership_checked
           read is VOUCHED (its disposition names the resolveOwnedStore ownership check); the
           unvouched figure stays 2 -- the new site is not one of the two. */
        /* 24 -> 25 [2026-12-14, `P04-P2-03`]: the per-order applied-discount read is VOUCHED --
           its disposition names the agreement cases that drive the tile, the series and the
           `/analytics` figure together, and the currency suite's second-store decoy on all ten
           period arms. The unvouched figure stays 2, which is the half that must not grow. */
        $this->assertSame(25, $vouched, 'the vouched-for count moved');
        $this->assertSame(2, $declared, 'the declared-but-unvouched count moved');
        $this->assertSame(
            self::TOTAL_SITES - self::TOTALS['principal'],
            $vouched + $declared,
            'the two halves do not add up to the non-principal total'
        );
    }
}
