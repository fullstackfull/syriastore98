<?php

namespace Tests\Feature\Security;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * P05-19 — THE DOWNLOADABLE-SALES REPORT IS BUILT BY A DATATABLE, AND THE DATATABLE WAS NOT IN THE
 * CENSUS.
 * =================================================================================================
 *
 * `ReportController::OrderDownlodableReport()` does not query anything. It type-hints
 * `App\DataTables\SalesDownloadableProductDataTable`, and that class holds BOTH halves of the
 * report: `query()` builds the row set and `dataTable()` formats each cell. `app/DataTables/` is in
 * none of `Tests\Support\Analytics\AnalyticsTenancyCensus`' `FILES` or `DIRECTORIES`, so every read
 * in it was outside the P05-19 measurement — which is the tenancy skill's §7 failure in a fifth
 * dress: the census was keyed on the CONTROLLER, and this report's reads are not in a controller.
 *
 * TWO INDEPENDENT FINDINGS, each with its own case below.
 *
 * ---------------------------------------------------------------------------------------------
 * (A) THE STORELESS PLATFORM OPERATOR READ STORE 1'S REPORT. Live, unconditional, no fixture tricks.
 * ---------------------------------------------------------------------------------------------
 *
 * `query()` said `->where('orders.store_id', getCurrentStore())`. `helper.php`'s `getCurrentStore()`
 * ends in a HARD-CODED LITERAL 1 for a user whose `type` is `'super admin'` and whose
 * `current_store` is empty, and store 1 is an ordinary merchant's tenant. The owner's direction of
 * 2026-11-21 (GAP-223(b)) is that such an operator must NEVER default to store 1's tenant data, and
 * `App\Support\Tenancy\OperatorStoreSelection::reportStoreId()` exists to express it — every one of
 * the other report handlers in `ReportController` calls it. This one did not, because the predicate
 * is not in `ReportController` and the GAP-223(b) sweep read that file.
 *
 * So the operator was served one unlucky merchant's order references, customer names, product names
 * and downloadable-file URLs. `NO_STORE = 0` rather than null is deliberate and
 * `OperatorStoreSelection`'s docblock says why: `where('store_id', null)` compiles to
 * `store_id IS NULL`, and this database really holds rows with a null `store_id`, so a null sentinel
 * matches a different set rather than nothing.
 *
 * ---------------------------------------------------------------------------------------------
 * (B) THE TWO FORMATTERS RESOLVED `product_json` IDS WITH NO STORE PREDICATE.
 * ---------------------------------------------------------------------------------------------
 *
 * `product_name` ran `Product::find($product['product_id'])` and
 * `ProductVariant::find($product['variant_id'])`; `attachment` ran the `::where('id', …)->first()`
 * spelling of the same two. Neither model confines anything: `Product` registers
 * `App\Scopes\StoreScope` but is absent from `config/tenancy.php`'s `scoped_models`, so
 * `StoreScope::isActiveFor()` short-circuits and the scope adds no predicate for ANY principal, and
 * `ProductVariant` registers no scope at all. It is the identical shape to the `Category::find()` /
 * `ProductBrand::find()` disclosure `ReportCategoryBrandTenantScopeTest` covers, and it leaks
 * strictly more: a foreign product's NAME, a foreign variant's NAME, and — through the `attachment`
 * column — the stored PATH of a foreign tenant's downloadable product file, rendered as an `<img
 * src>` the merchant's browser then fetches.
 *
 * THE PREMISE OF (B) IS STATED RATHER THAN IMPLIED, because it is a stored-data premise and not a
 * request one. The id comes from `orders.product_json`, so reaching it needs an order row in the
 * reader's own store whose `product_json` names a foreign product id. The CURRENT order writers bind
 * the two: `Api\DashboardController::createOrderViaApi()` and `OrderController::store()` each carry
 * `Product::where('id', …)->where('store_id', $store->id)`, and the storefront path builds its lines
 * from `Cart`, which IS in `scoped_models`. Those predicates are recent — the admin-API one records
 * itself as the fix for a cross-tenant stock drain on the prefix the shipped Flutter app calls — so
 * rows written before them can hold any id, and a writer that is added without the predicate puts
 * them back. This test therefore inserts the row directly and says so: it measures the REPORT's own
 * resolution, which is the only control on the read side, and which CLAUDE.md's standing rule
 * ("never let the scope be your only tenant check") says must exist whatever the writers do.
 *
 * ---------------------------------------------------------------------------------------------
 * WHY THIS IS A FEATURE TEST AND NOT A MySQL SCRIPT. CLAUDE.md warns that most of `ReportController`
 * answers HTTP 500 under the suite because of `MONTH(`/`YEAR(` in `selectRaw`, and that "at all" is
 * too strong. This handler's own range holds neither: it has no `selectRaw` date construct, and the
 * only MySQL-only expression in the datatable is the `JSON_TABLE` inside
 * `filterColumn('product_name')`, which fires only when a search keyword is sent. Every draw below
 * sends an empty search, so the handler runs on SQLite.
 *
 * EVERY CASE ASSERTS THE DRAW SUCCEEDED BEFORE READING IT. yajra answers a formatter exception with
 * HTTP 200 and `{"data":[],"error":"…"}`, which satisfies every "the foreign name is absent"
 * assertion for the wrong reason; `ReportPermission` answers an ajax request with 403, which
 * satisfies it too. So each draw asserts 200, asserts the body carries no `"error"` key, and carries
 * a positive control row.
 */
class DownloadableReportTenantScopeTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const URI = '/order-downloadable-reports';

    private const AJAX = [
        'X-Requested-With' => 'XMLHttpRequest',
        'Accept' => 'application/json',
    ];

    /**
     * PUSH THE PRODUCT IDS AWAY FROM THE STORE IDS BEFORE ANY FIXTURE ROW IS MADE.
     *
     * The tenancy skill's item 15: a fixture whose numbers coincide cannot tell two readings apart.
     * Measured on the first run of this file — the reader's store was id 1 and the victim's product
     * was id 1, so a repair that scoped `products` by the PRODUCT id instead of the store id would
     * have passed. Burning rows makes `products.id` and `product_variants.id` start well above any
     * store id, so the two can never be the same integer by accident.
     */
    private function separateTheIdSpaces(): void
    {
        for ($i = 0; $i < 20; $i++) {
            $burnt = (int) DB::table('products')->insertGetId([
                'name' => 'id-spacer-' . $i,
                'slug' => 'id-spacer-' . $i,
                'status' => 0,
                'price' => 0,
                'product_stock' => 0,
                'track_stock' => 0,
                'variant_product' => 0,
                'store_id' => 999000 + $i,
                'created_by' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            DB::table('product_variants')->insert([
                'product_id' => $burnt,
                'variant' => 'id-spacer-' . $i,
                'sku' => 'IDSPACER' . $i,
                'price' => 0,
                'stock' => 0,
                'store_id' => 999000 + $i,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        DB::table('products')->where('name', 'like', 'id-spacer-%')->delete();
        DB::table('product_variants')->where('variant', 'like', 'id-spacer-%')->delete();
    }

    /** @return array{0: \App\Models\User, 1: \App\Models\Store} */
    private function merchantWhoMayRead(): array
    {
        [$merchant, $store] = $this->makeTenant();
        $this->grantPermission($merchant, 'Manage Order Reports');
        Cache::forget('admin_details');

        return [$merchant, $store];
    }

    /**
     * A product and a variant belonging to one store, inserted raw.
     *
     * RAW, NOT ELOQUENT, FOR THE READ-BACK REASON CLAUDE.md GIVES: `Product` is `Cachable`, so an
     * Eloquent read in this test could serve a cached instance and the premise assertions below
     * would be measuring the cache rather than the table.
     *
     * @return array{0: int, 1: int, 2: string, 3: string, 4: string}
     *         [productId, variantId, productName, variantName, downloadablePath]
     */
    private function catalogue(int $storeId, int $ownerId, string $marker): array
    {
        $productName = 'ZZProd' . $marker;
        $variantName = 'ZZVar' . $marker;
        $downloadable = 'uploads/zzfile' . strtolower($marker) . '.zip';

        $productId = (int) DB::table('products')->insertGetId([
            'name' => $productName,
            'slug' => 'zzprod-' . strtolower($marker),
            'category_id' => null,
            'status' => 1,
            'price' => 10.00,
            'product_stock' => 5,
            'track_stock' => 0,
            'variant_product' => 1,
            'downloadable_product' => $downloadable,
            'store_id' => $storeId,
            'created_by' => $ownerId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $variantId = (int) DB::table('product_variants')->insertGetId([
            'product_id' => $productId,
            'variant' => $variantName,
            'sku' => 'SKU' . $marker,
            'price' => 10.00,
            'stock' => 5,
            'downloadable_product' => $downloadable,
            'store_id' => $storeId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return [$productId, $variantId, $productName, $variantName, $downloadable];
    }

    private function order(int $storeId, string $ref, int $productId, int $variantId): void
    {
        DB::table('orders')->insert([
            'product_order_id' => $ref,
            'store_id' => $storeId,
            'customer_id' => 0,
            'is_guest' => 1,
            'delivered_status' => 0,
            'final_price' => 10.00,
            'product_id' => (string) $productId,
            'product_json' => json_encode([[
                'product_id' => $productId,
                'variant_id' => $variantId,
                'quantity' => 1,
                'price' => 10.00,
            ]]),
            'order_date' => '2026-02-10 10:00:00',
            'created_at' => '2026-02-10 10:00:00',
            'updated_at' => '2026-02-10 10:00:00',
        ]);
    }

    /** The yajra draw, with an empty search so `filterColumn('product_name')`'s JSON_TABLE never runs. */
    private function draw(\App\Models\User $actor): string
    {
        $query = ['draw' => 1, 'start' => 0, 'length' => 50];

        foreach (['order_id', 'product_name', 'customer', 'attachment', 'created_at'] as $i => $name) {
            $query["columns[{$i}][data]"] = $name;
            $query["columns[{$i}][name]"] = $name;
            $query["columns[{$i}][searchable]"] = 'true';
            $query["columns[{$i}][orderable]"] = 'true';
            $query["columns[{$i}][search][value]"] = '';
            $query["columns[{$i}][search][regex]"] = 'false';
        }

        $query['order[0][column]'] = 0;
        $query['order[0][dir]'] = 'desc';
        $query['search[value]'] = '';
        $query['search[regex]'] = 'false';

        $response = $this->actingAs($actor->fresh())
            ->withHeaders(self::AJAX)
            ->get(self::URI . '?' . http_build_query($query));

        $this->assertNotSame(404, $response->status(), self::URI . ': the route does not exist, so every absence assertion below is satisfied by a 404.');
        $this->assertSame(200, $response->status(), self::URI . ': the handler did not run (HTTP ' . $response->status() . '), so nothing below measures the report.');

        $body = (string) $response->getContent();

        $this->assertStringNotContainsString('"error"', $body,
            'The draw carried a formatter exception, so yajra replaced every row with an error '
            . 'message and an absence assertion proves nothing.');

        return $body;
    }

    // ---------------------------------------------------------------------------------------
    // (B) THE FORMATTERS
    // ---------------------------------------------------------------------------------------

    public function test_a_merchant_is_not_shown_another_tenants_product_name_or_downloadable_file(): void
    {
        $this->separateTheIdSpaces();

        [$merchant, $store] = $this->merchantWhoMayRead();
        [$victimOwner, $victimStore] = $this->makeTenant();

        [$foreignProduct, $foreignVariant, $foreignName, $foreignVariantName, $foreignFile]
            = $this->catalogue((int) $victimStore->id, (int) $victimOwner->id, 'Victim');
        [$ownProduct, $ownVariant, $ownName] = $this->catalogue((int) $store->id, (int) $merchant->id, 'Mine');

        $this->assertNotSame((int) $store->id, $foreignProduct, 'Premise: the reader\'s store id and the foreign product id are different integers, so a repair keyed on the wrong one cannot pass.');
        $this->assertNotSame((int) $store->id, $foreignVariant, 'Premise: the reader\'s store id and the foreign variant id are different integers.');

        /*
         * PREMISES, read raw. (1) The two tenants are distinct. (2) The foreign catalogue rows
         * really belong to the victim. (3) The order under test is the READER's own — the finding is
         * not "a merchant sees a foreign order", it is "a merchant's own order names a foreign row
         * and the report resolves it".
         */
        $this->assertNotSame((int) $store->id, (int) $victimStore->id, 'Premise: the two stores are distinct.');
        $foreignRow = DB::table('products')->where('id', $foreignProduct)->first();
        $this->assertNotNull($foreignRow, 'Premise: the victim product row exists.');
        $this->assertSame((int) $victimStore->id, (int) $foreignRow->store_id, 'Premise: it belongs to the victim store.');
        $this->assertSame($foreignFile, (string) $foreignRow->downloadable_product, 'Premise: it carries the probe file path.');

        $this->order((int) $store->id, 'DL-FOREIGN', $foreignProduct, $foreignVariant);
        $this->order((int) $store->id, 'DL-OWN', $ownProduct, $ownVariant);

        $body = $this->draw($merchant);

        /* POSITIVE CONTROL FIRST: the report really renders names and files for rows it may read,
           so an absence below is a refusal and not an empty screen. */
        $this->assertStringContainsString('DL-OWN', $body, 'The reader\'s own order is missing, so this draw measures nothing.');
        $this->assertStringContainsString($ownName, $body, 'The report did not render the reader\'s OWN product name, so every absence below is vacuous.');

        $this->assertStringNotContainsString($foreignName, $body,
            "Another tenant's PRODUCT NAME was rendered into the downloadable-sales report. "
            . 'The `product_name` formatter resolves `product_json`\'s product id with '
            . '`Product::find()`, and `Product` adds no predicate for any principal.');

        $this->assertStringNotContainsString($foreignVariantName, $body,
            "Another tenant's VARIANT NAME was rendered into the downloadable-sales report. "
            . 'Scoping the product does not scope the variant: `ProductVariant` registers no '
            . 'global scope at all.');

        $this->assertStringNotContainsString(basename($foreignFile), $body,
            "Another tenant's DOWNLOADABLE PRODUCT FILE path was rendered into the report's "
            . '`attachment` column as an <img src>, which the reader\'s browser then fetches.');
    }

    /**
     * THE PLAIN CROSS-TENANT QUESTION, ASKED DIRECTLY: another merchant's ORDER is not in this
     * merchant's report.
     *
     * This limb was already sound before the repair — for a merchant `reportStoreId()` is
     * `(int) getCurrentStore()`, which is their own store — and it is driven here because `Order`
     * is in none of `config/tenancy.php`'s `scoped_models` and registers no scope at all, so the
     * predicate written at that call site is the ONLY thing confining the row set, and no other
     * case in THIS file would redden if it were deleted outright.
     *
     * NOT THE ONLY COVERAGE, STATED SO THIS IS NOT READ AS A NEW FINDING: it is also driven by
     * `tests/Feature/Reports/DownloadableProductReportPeriodTest`'s `DL-MINE` / `DL-THEIRS` case,
     * which was written for the period filter. This one adds the half that case does not ask —
     * that the foreign order's PRODUCT NAME does not arrive with it — and keeps the property
     * asserted inside the suite a reviewer of this repair will run.
     */
    public function test_a_merchant_is_not_shown_another_tenants_orders(): void
    {
        $this->separateTheIdSpaces();

        [$merchant, $store] = $this->merchantWhoMayRead();
        [$victimOwner, $victimStore] = $this->makeTenant();

        [$victimProduct, $victimVariant, $victimName] = $this->catalogue((int) $victimStore->id, (int) $victimOwner->id, 'OtherOrder');
        [$ownProduct, $ownVariant] = $this->catalogue((int) $store->id, (int) $merchant->id, 'OwnOrder');

        /* The foreign order is in the VICTIM's store, which is the difference from the formatter
           case above: there the order was the reader's own and only the product was foreign. */
        $this->order((int) $victimStore->id, 'DL-OTHER-TENANT', $victimProduct, $victimVariant);
        $this->order((int) $store->id, 'DL-OURS', $ownProduct, $ownVariant);

        $this->assertNotSame((int) $store->id, (int) $victimStore->id, 'Premise: the two stores are distinct.');
        $this->assertSame(
            (int) $victimStore->id,
            (int) DB::table('orders')->where('product_order_id', 'DL-OTHER-TENANT')->value('store_id'),
            "Premise: the foreign order really belongs to the victim's store."
        );

        $body = $this->draw($merchant);

        $this->assertStringContainsString('DL-OURS', $body, 'The reader lost their own order, so this case measures nothing.');

        $this->assertStringNotContainsString('DL-OTHER-TENANT', $body,
            "Another tenant's ORDER is listed in this merchant's downloadable-sales report. "
            . '`Order` is in none of `config/tenancy.php`\'s `scoped_models` and registers no '
            . 'global scope at all, so the predicate written at this call site is the only thing '
            . 'confining the row set.');

        $this->assertStringNotContainsString($victimName, $body,
            "Another tenant's product name arrived with their order.");
    }

    /**
     * THE ORDER'S OWN ROW IS STILL THERE. A guard that dropped the row rather than the foreign name
     * would satisfy the case above and would lose the merchant an order from their own report.
     */
    public function test_an_order_naming_a_foreign_product_is_still_listed_without_its_name(): void
    {
        [$merchant, $store] = $this->merchantWhoMayRead();
        [$victimOwner, $victimStore] = $this->makeTenant();

        [$foreignProduct, $foreignVariant] = $this->catalogue((int) $victimStore->id, (int) $victimOwner->id, 'Dropped');

        $this->order((int) $store->id, 'DL-STILL-LISTED', $foreignProduct, $foreignVariant);

        $body = $this->draw($merchant);

        $this->assertStringContainsString('DL-STILL-LISTED', $body,
            'The order vanished from the merchant\'s own report. The repair must withhold the '
            . 'foreign NAME, not the merchant\'s own order.');
    }

    // ---------------------------------------------------------------------------------------
    // (A) THE STORELESS OPERATOR
    // ---------------------------------------------------------------------------------------

    public function test_the_platform_operator_who_has_chosen_no_store_is_not_served_store_one(): void
    {
        [$owner] = $this->makeTenant();

        /*
         * STORE 1 IS THE SUBJECT HERE, so its id is asserted rather than avoided. (The tenancy
         * skill's item 15 says to build a store whose id is neither 1 nor its owner's — that rule
         * exists so a wrong-folder mutant cannot survive on coincident numbers. Here the literal 1
         * in `getCurrentStore()` IS the defect, so the premise is that the victim really is store
         * 1, and the operator's own id is asserted to differ from it.)
         */
        $storeOne = DB::table('stores')->where('id', 1)->first();
        $this->assertNotNull($storeOne, 'Premise: store 1 exists in this fixture.');

        $victimStoreId = 1;
        [$victimProduct, $victimVariant, $victimName] = $this->catalogue(
            $victimStoreId,
            (int) $storeOne->created_by,
            'StoreOne'
        );
        $this->order($victimStoreId, 'DL-STORE-ONE', $victimProduct, $victimVariant);

        $operator = $this->makeMerchant([
            'type' => 'super admin',
            'current_store' => null,
        ]);
        Cache::forget('admin_details');

        $this->assertSame('super admin', (string) $operator->type, 'Premise: the principal is the platform operator.');
        $this->assertEmpty($operator->current_store, 'Premise: the operator has selected no store.');
        $this->assertNotSame($victimStoreId, (int) $operator->id, 'Premise: the operator\'s own id is not the victim store id, so a confusion of the two cannot pass this.');

        /* PREMISE THAT THE DEFECT IS REACHABLE AT ALL: the helper this report used really answers
           the literal 1 for this principal. Without it, a fixture that happened to resolve
           something else would make the absence assertion vacuous. */
        $this->actingAs($operator->fresh());
        $this->assertSame(1, (int) getCurrentStore(), 'Premise: getCurrentStore() answers the hard-coded literal 1 for a storeless operator.');
        $this->assertSame(
            \App\Support\Tenancy\OperatorStoreSelection::NO_STORE,
            \App\Support\Tenancy\OperatorStoreSelection::reportStoreId(),
            'Premise: OperatorStoreSelection refuses this principal, so it is the right source.'
        );

        $body = $this->draw($operator);

        $this->assertStringNotContainsString('DL-STORE-ONE', $body,
            "The platform operator who has selected NO store was served store 1's order "
            . 'references. Store 1 is an ordinary merchant\'s tenant and the owner\'s direction of '
            . '2026-11-21 is that a storeless operator must never default to it. Every other '
            . 'handler in the reports centre reads '
            . 'OperatorStoreSelection::reportStoreId(); this report\'s predicate is in the '
            . 'DataTable, which the sweep that introduced that helper did not read.');

        $this->assertStringNotContainsString($victimName, $body,
            "The storeless operator was served store 1's product names.");
    }

    /**
     * THE OPERATOR WHO HAS CHOSEN A STORE IS UNCHANGED. The repair must narrow the storeless
     * operator only: a predicate that refused every operator would satisfy the case above and would
     * break the screen for the principal the product intends it for.
     */
    public function test_an_operator_who_has_selected_a_store_still_reads_that_store(): void
    {
        [$owner, $store] = $this->makeTenant();

        [$productId, $variantId, $productName] = $this->catalogue((int) $store->id, (int) $owner->id, 'Chosen');
        $this->order((int) $store->id, 'DL-CHOSEN', $productId, $variantId);

        $operator = $this->makeMerchant([
            'type' => 'super admin',
            'current_store' => $store->id,
        ]);
        Cache::forget('admin_details');

        $this->assertSame((int) $store->id, (int) $operator->current_store, 'Premise: the operator has selected this store.');

        $body = $this->draw($operator);

        $this->assertStringContainsString('DL-CHOSEN', $body,
            'An operator who HAS selected a store no longer reads its downloadable-sales report. '
            . 'The repair narrowed more than the storeless case.');
        $this->assertStringContainsString($productName, $body,
            'The selected store\'s own product name is gone from the operator\'s report.');
    }

    /**
     * THE `products` JOIN, ASSERTED ON THE EXECUTED STATEMENT — AND THE REASON IT CANNOT BE
     * ASSERTED ON THE RESPONSE IS STATED RATHER THAN WORKED AROUND.
     *
     * `query()` joins `products` on `orders.product_id = products.id` and selects
     * `products.name as product_name`. That column is the table's SORT and search key; the value
     * the merchant READS is overwritten by `editColumn('product_name')`, which is why the two cases
     * above cannot see this join at all. MEASURED: deleting the join's store predicate leaves all
     * six other cases in this file green.
     *
     * So the property is asserted where it exists — in the statement the database runs. Captured
     * with `DB::listen()` rather than read out of yajra's `queries` debug key, so the case does not
     * depend on `APP_DEBUG` (CLAUDE.md: a harness that reads the debug bar measures a different
     * product).
     *
     * BOTH DIRECTIONS. The join must carry a `products.store_id` condition, AND it must still be a
     * LEFT join: moving the condition into a `WHERE` would be false for every unmatched row and
     * would silently drop every multi-line order — `orders.product_id` is a comma-joined string of
     * ids, so most real orders never match this join at all. The positive control is the case
     * above that still finds `DL-OWNER`.
     */
    public function test_the_products_join_is_confined_to_the_report_store(): void
    {
        $this->separateTheIdSpaces();

        [$merchant, $store] = $this->merchantWhoMayRead();
        [$victimOwner, $victimStore] = $this->makeTenant();

        [$foreignProduct, $foreignVariant] = $this->catalogue((int) $victimStore->id, (int) $victimOwner->id, 'Join');
        $this->order((int) $store->id, 'DL-JOIN', $foreignProduct, $foreignVariant);

        $statements = [];
        DB::listen(static function ($query) use (&$statements): void {
            $statements[] = ['sql' => $query->sql, 'bindings' => $query->bindings];
        });

        $this->draw($merchant);

        $joins = array_values(array_filter(
            $statements,
            static fn (array $s): bool => str_contains($s['sql'], 'from "orders"')
                && str_contains($s['sql'], 'join "products"')
        ));

        /* PREMISE: the statement this case is about really ran. A filter that matched nothing would
           make the loop below vacuous — the §7 failure where a census reads like one that looked
           and found nothing. */
        $this->assertNotSame([], $joins,
            'No statement joining `orders` to `products` was executed, so this case measures '
            . 'nothing. The report may have stopped joining, in which case delete this test and '
            . 'say so.');

        foreach ($joins as $statement) {
            $this->assertStringContainsString('"products"."store_id"', $statement['sql'], sprintf(
                "The `products` join in the downloadable-sales report carries NO store predicate,\n"
                . "so `products.name as product_name` — this table's sort key — was read from any\n"
                . "tenant's catalogue. Statement:\n  %s",
                $statement['sql']
            ));

            $this->assertSame(2, count(array_filter(
                $statement['bindings'],
                static fn ($b): bool => (int) $b === (int) $store->id
            )), sprintf(
                "The report's store id is bound %d times, not twice. It belongs in BOTH the join\n"
                . "condition and the `orders` predicate; one of the two is missing or is bound to\n"
                . "something else. Statement:\n  %s",
                count(array_filter($statement['bindings'], static fn ($b): bool => (int) $b === (int) $store->id)),
                $statement['sql']
            ));

            $this->assertStringContainsString('left join "products"', $statement['sql'],
                'The join is no longer a LEFT join. `orders.product_id` is a comma-joined string '
                . 'of ids, so an inner join would drop every multi-line order from the merchant\'s '
                . 'own report.');
        }
    }

    /**
     * THE SECOND LIMB OF THE SAME EXPRESSION: A PRINCIPAL WHO RESOLVES NO STORE AT ALL.
     *
     * `getCurrentStore()` returns NULL for a type-`admin` merchant with no `current_store` and no
     * store of their own, and `where('store_id', null)` compiles to `store_id IS NULL`. That is not
     * "no rows" — this database holds orders whose `store_id` is null (there is a standing report
     * script for them, `tests/Support/Security/bin/report-null-store-orders.php`), and they belong
     * to no tenant and to every tenant's business. `OperatorStoreSelection::NO_STORE` is 0, which
     * `stores.id` can never be, so the predicate selects nothing instead.
     *
     * Such a merchant IS admitted to the report: `ReportAccess::permits()`'s second limb passes any
     * principal who is their own `creatorId()`, which a type-`admin` row always is.
     */
    public function test_a_merchant_with_no_resolvable_store_is_not_served_the_orphaned_orders(): void
    {
        $this->separateTheIdSpaces();

        $storeless = $this->makeMerchant(['current_store' => null]);
        Cache::forget('admin_details');

        /* An order attributed to NO store, which is the set `store_id IS NULL` selects. */
        [$orphanProduct, $orphanVariant, $orphanName] = $this->catalogue(0, (int) $storeless->id, 'Orphan');
        DB::table('products')->where('id', $orphanProduct)->update(['store_id' => null]);
        DB::table('orders')->insert([
            'product_order_id' => 'DL-ORPHAN',
            'store_id' => null,
            'customer_id' => 0,
            'is_guest' => 1,
            'delivered_status' => 0,
            'final_price' => 10.00,
            'product_id' => (string) $orphanProduct,
            'product_json' => json_encode([['product_id' => $orphanProduct, 'variant_id' => $orphanVariant, 'quantity' => 1, 'price' => 10.00]]),
            'order_date' => '2026-02-10 10:00:00',
            'created_at' => '2026-02-10 10:00:00',
            'updated_at' => '2026-02-10 10:00:00',
        ]);

        /* PREMISES. The principal really resolves nothing, the row really has a null store, and
           `ReportAccess` really admits this principal — without the last one a 403 would satisfy
           the absence assertion. */
        $this->actingAs($storeless->fresh());
        $this->assertNull(getCurrentStore(), 'Premise: this principal resolves no store, so the old predicate was `store_id IS NULL`.');
        $this->assertSame(
            \App\Support\Tenancy\OperatorStoreSelection::NO_STORE,
            \App\Support\Tenancy\OperatorStoreSelection::reportStoreId(),
            'Premise: OperatorStoreSelection answers the unreachable sentinel for this principal.'
        );
        $this->assertTrue(
            \App\Services\ReportAccess::permits($storeless->fresh(), 'Manage Order Reports'),
            'Premise: this principal is admitted to the report, so an absence below is the predicate and not the gate.'
        );
        $this->assertNull(DB::table('orders')->where('product_order_id', 'DL-ORPHAN')->value('store_id'), 'Premise: the order really carries a null store_id.');

        $body = $this->draw($storeless);

        $this->assertStringNotContainsString('DL-ORPHAN', $body,
            'A merchant who resolves no store was served the platform\'s ORPHANED orders, because '
            . '`where(store_id, null)` is `store_id IS NULL` and those rows exist. '
            . '`OperatorStoreSelection::NO_STORE` is 0 precisely so that a refusal selects nothing.');

        $this->assertStringNotContainsString($orphanName, $body,
            'The orphaned order\'s product name reached a principal who owns no store.');
    }

    /**
     * AND THE MERCHANT OWNER IS UNCHANGED, which is the principal this screen is for.
     * `OperatorStoreSelection::reportStoreId()` is `getCurrentStore()` for everyone who is not a
     * storeless operator, so this must read exactly as it did before.
     */
    public function test_a_merchant_owner_still_reads_their_own_report(): void
    {
        [$merchant, $store] = $this->merchantWhoMayRead();

        [$productId, $variantId, $productName, $variantName, $file] = $this->catalogue((int) $store->id, (int) $merchant->id, 'Owner');
        $this->order((int) $store->id, 'DL-OWNER', $productId, $variantId);

        $body = $this->draw($merchant);

        $this->assertStringContainsString('DL-OWNER', $body, 'The merchant lost their own order.');
        $this->assertStringContainsString($productName, $body, 'The merchant lost their own product name.');
        $this->assertStringContainsString($variantName, $body, 'The merchant lost their own variant name.');
        $this->assertStringContainsString(basename($file), $body, 'The merchant lost their own downloadable file link.');
    }
}
