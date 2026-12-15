<?php

namespace Tests\Feature\Commerce;

use App\Models\Product;
use App\Services\StockCorrections;
use App\Services\StockMovement;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\StripsSourceComments;

/**
 * `INV-003` — THE MERCHANT'S ANSWER TO *"WHY IS THIS 7 AND NOT 9"*.
 * =================================================================================================
 *
 * `Inv003StockCorrectionRecordTest` drives the RECORD -- which doors write rows and what the rows
 * say. This file drives the READ: the route, the handler's authorization, the tenancy confinement,
 * and the rendered screen in both languages.
 *
 * -------------------------------------------------------------------------------------------------
 * WHY THE TENANCY CASE IS THE MOST IMPORTANT ONE HERE
 * -------------------------------------------------------------------------------------------------
 *
 * `Product` carries a `StoreScope` and is **not** in `config/tenancy.php`'s `scoped_models`, so
 * `StoreScope::isActiveFor()` short-circuits and the scope adds NO predicate for any principal.
 * CLAUDE.md records what that has cost: `Product::find($id)` reaching every tenant's catalogue was
 * the S19 stock drain, and a bare `find($id)` deleted any store's review. This handler's lookup is
 * deliberately UNFILTERED -- so that *"not yours"* and *"no such product"* stay distinguishable --
 * and the comparison on the next line is the whole control. A test that only drove the owner would
 * pass against a handler with no comparison at all.
 *
 * **AND THE REFUSAL IS KEYED ON THE REASON AND NOT ON THE STATUS**, because every door here answers
 * 302: a missing product and another store's product are opposite facts behind the same code, which
 * is the trap `GAP-307` records in CLAUDE.md.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT THE SCREEN MUST NOT DO, asserted rather than left to review
 * -------------------------------------------------------------------------------------------------
 *
 * It must print no running balance and compute nothing: D-15 forbids inferring stock from anything
 * but `products.product_stock`, and a running figure on this screen is that inference in a
 * merchant-friendly costume. {@see test_the_assembler_computes_no_balance_and_no_total} asks that of
 * the assembler's source with comments stripped, because a docblock explaining that there is no
 * `array_sum` would otherwise satisfy a naive census -- CLAUDE.md's comment-census trap.
 */
class Inv003StockHistoryScreenTest extends SecurityTestCase
{
    use RefreshDatabase;
    use StripsSourceComments;

    protected function setUp(): void
    {
        parent::setUp();

        /* `APP_DEBUG` OFF. CLAUDE.md: with it on, the debug bar injects its own markup and a
           contrast or content assertion measures the bar rather than the product. */
        config(['app.debug' => false]);

        $this->assertTrue(\Illuminate\Support\Facades\Schema::hasTable('stock_corrections'),
            'PREMISE: `stock_corrections` is missing, so the screen has nothing to show.');
        $this->assertTrue(\Illuminate\Support\Facades\Schema::hasTable('stock_movements'),
            'PREMISE: `stock_movements` is missing, so the movement half of the screen is untestable.');
    }

    // =============================================================================================
    // premises
    // =============================================================================================

    /**
     * PREMISE: THE ROUTE IS DECLARED ONCE AND CARRIES THE GROUP'S MIDDLEWARE.
     *
     * A later declaration REPLACES an earlier one for the same method+URI and silently drops the
     * earlier middleware, and module route files load after `routes/web.php`. Keyed on the ACTION
     * rather than on one spelling of the path, because keying a completeness claim on a path
     * spelling is how a route-coverage gate reported 13 undriven routes where there were zero.
     */
    public function test_the_premise_that_the_route_is_declared_once_and_guarded(): void
    {
        $matching = [];

        foreach (Route::getRoutes() as $route) {
            if ($route->getActionName() === \App\Http\Controllers\InventoryController::class . '@history') {
                $matching[] = $route;
            }
        }

        $this->assertCount(1, $matching,
            'the history handler is reachable through ' . count($matching) . ' declarations. A '
            . 'second one for the same method+URI replaces the first and drops its middleware.');

        $this->assertSame(['GET', 'HEAD'], $matching[0]->methods(),
            'the history door answers more than GET. It is a pure read and the controller declares '
            . 'no other verb for it.');

        foreach (['auth', 'xss'] as $middleware) {
            $this->assertContains($middleware, $matching[0]->gatherMiddleware(),
                'the route does not carry `' . $middleware . '`, so the signed-out case below '
                . 'would be asserting a property the group no longer provides.');
        }
    }

    /** A SIGNED-OUT VISITOR CANNOT OPEN IT. */
    public function test_a_signed_out_visitor_cannot_open_it(): void
    {
        [, $store] = $this->makeTenant();
        $product = $this->product($store, 'Anonymous kettle', 5);

        $this->get(route('inventory.history', $product->id))->assertRedirect(route('login'));
    }

    // =============================================================================================
    // the three principals
    // =============================================================================================

    /** THE TENANT OWNER, who may hold no Laratrust role at all. */
    public function test_the_tenant_owner_reads_their_own_history(): void
    {
        [$merchant, $store] = $this->makeTenant();
        $product = $this->product($store, 'Owner kettle', 7);

        StockCorrections::record([
            'store_id' => $store->id, 'product_id' => $product->id,
            'quantity_before' => 9, 'quantity_after' => 7,
            'source' => StockCorrections::SOURCE_MERCHANT_FORM,
            'event' => StockCorrections::EVENT_PRODUCT_UPDATE,
        ]);

        $response = $this->actingAs($merchant)->get(route('inventory.history', $product->id));

        $response->assertOk();
        $response->assertSee('Owner kettle');
        $response->assertSee('The figure changed from 9 to 7');
        $response->assertSee('Typed on your product page');
    }

    /** THE PLATFORM OPERATOR, whom `isAbleTo()` alone refuses. */
    public function test_the_platform_operator_reads_the_selected_stores_history(): void
    {
        [, $store] = $this->makeTenant();
        $product = $this->product($store, 'Operator kettle', 4);

        $operator = $this->makePlatformAdmin();
        $operator->current_store = $store->id;
        $operator->save();

        $this->actingAs($operator->fresh())
            ->get(route('inventory.history', $product->id))
            ->assertOk()
            ->assertSee('Operator kettle');
    }

    /** A STAFF MEMBER WITHOUT THE SEEDED PERMISSION IS REFUSED BY THE GATE. */
    public function test_a_staff_member_without_the_permission_is_refused(): void
    {
        [$merchant, $store] = $this->makeTenant();
        $product = $this->product($store, 'Staff kettle', 2);

        $staff = $this->makeStaff($merchant);
        $staff->current_store = $store->id;
        $staff->save();

        $this->actingAs($staff->fresh())
            ->get(route('inventory.history', $product->id))
            ->assertRedirect(route('dashboard'))
            ->assertSessionHas('error', __('Permission denied.'));
    }

    // =============================================================================================
    // tenancy — the case the missing scope makes load-bearing
    // =============================================================================================

    /**
     * ANOTHER STORE'S PRODUCT IS REFUSED, AND THE REFUSAL SAYS WHICH FACT IT IS.
     *
     * Not "not found": a merchant chasing a stale link must not be told their own product does not
     * exist, and a store must not learn that another store's id names a real product. The two
     * sentences differ and both doors answer 302, so the REASON is the assertion.
     */
    public function test_another_stores_product_is_refused_for_the_right_reason(): void
    {
        [$merchantA, $storeA] = $this->makeTenant();
        [, $storeB] = $this->makeTenant();

        $foreign = $this->product($storeB, 'Foreign kettle', 3);

        StockCorrections::record([
            'store_id' => $storeB->id, 'product_id' => $foreign->id,
            'quantity_before' => 10, 'quantity_after' => 3,
            'source' => StockCorrections::SOURCE_MERCHANT_FORM,
            'event' => StockCorrections::EVENT_PRODUCT_UPDATE,
        ]);

        $response = $this->actingAs($merchantA)->get(route('inventory.history', $foreign->id));

        $response->assertRedirect(route('inventory.index'));
        $response->assertSessionHas('error', __('That product belongs to another store.'));

        $this->assertNotSame(__('Product not found.'), session('error'),
            'another store\'s product was refused as "not found", which tells the caller the '
            . 'opposite of the truth and tells a merchant their own product is missing');
    }

    /** A PRODUCT THAT DOES NOT EXIST IS "not found", which is the other fact. */
    public function test_a_product_that_does_not_exist_says_not_found(): void
    {
        [$merchant, $store] = $this->makeTenant();
        $this->product($store, 'Real kettle', 1);

        $response = $this->actingAs($merchant)->get(route('inventory.history', 987654));

        $response->assertRedirect(route('inventory.index'));
        $response->assertSessionHas('error', __('Product not found.'));
    }

    /**
     * ONE STORE'S HISTORY ROWS ARE NOT PRINTED ON ANOTHER'S SCREEN — IN **BOTH** RECORDS.
     *
     * **THE MOVEMENT HALF WAS MISSING UNTIL THE MUTATION ROSTER SAID SO, AND THAT IS WHY IT IS
     * WRITTEN OUT HERE RATHER THAN TIDIED IN.** This case seeded a foreign CORRECTION only, so
     * `mutate-inv003-stock-corrections.py`'s *"the store predicate on the movement read behind the
     * screen"* mutation — deleting `->where('store_id', …)` from
     * `StockMovement::forProductLines()` — **SURVIVED**: the screen really would have printed
     * another tenant's movements for a product id that happened to collide, and this case reported
     * green. Two records behind one screen need two seeded rows, and the obvious version of this
     * test only ever had one. The roster now catches both halves.
     */
    public function test_another_stores_rows_are_not_on_this_stores_screen(): void
    {
        [$merchantA, $storeA] = $this->makeTenant();
        [, $storeB] = $this->makeTenant();

        $mine = $this->product($storeA, 'Mine', 5);

        /* A row for store B naming MY product id — the shape a mis-keyed row takes. */
        StockCorrections::record([
            'store_id' => $storeB->id, 'product_id' => $mine->id,
            'quantity_before' => 99, 'quantity_after' => 98,
            'source' => StockCorrections::SOURCE_SHOPIFY_IMPORT,
            'event' => StockCorrections::EVENT_PRODUCT_UPDATE,
        ]);

        /* AND THE SAME SHAPE IN THE OTHER RECORD. `forProductLines()` reads `stock_movements` with
           its own predicate, so a correction-only fixture cannot test it. */
        StockMovement::record([
            'store_id' => $storeB->id,
            'order_id' => 9191,
            'product_id' => $mine->id,
            'direction' => StockMovement::OUT,
            'quantity' => 7,
            'applied' => true,
            'reason' => StockMovement::REASON_ORDER_PLACE,
        ]);

        $response = $this->actingAs($merchantA)->get(route('inventory.history', $mine->id));

        $response->assertOk();
        $response->assertDontSee('The figure changed from 99 to 98');
        $response->assertDontSee('An order took 7 units');
        $response->assertDontSee('Order #9191');
        $response->assertSee('Nothing has been recorded for this product yet.');

        /* AND THE PREMISE, so neither absence above can be satisfied by a record that was never
           written: both rows really are in their tables, under store B. */
        $this->assertSame(1, (int) DB::table('stock_corrections')->where('store_id', $storeB->id)->count(),
            'the foreign correction was not written, so the absence assertion above proves nothing');
        $this->assertSame(1, (int) DB::table('stock_movements')->where('store_id', $storeB->id)->count(),
            'the foreign movement was not written, so the absence assertion above proves nothing');
    }

    // =============================================================================================
    // what the screen says
    // =============================================================================================

    /**
     * A VARIANT'S MOVEMENT IS ON THE SCREEN, AND THIS IS THE CASE A NAIVE READER LOSES ENTIRELY.
     *
     * A variant movement is recorded with `variant_id` and **`product_id` NULL** --
     * `ProductStockService::decrementVariantStock()` passes only the variant. So *"every movement
     * for product N"* keyed on `product_id` returns the product's own column's movements and none
     * of its variants', which on a variant product is every movement there is. Measured while
     * writing this screen; `StockMovement::forProductLines()` carries the note.
     */
    public function test_a_variants_movement_is_on_the_screen(): void
    {
        [$merchant, $store] = $this->makeTenant();
        $product = $this->product($store, 'Variant kettle', 0, ['variant_product' => 1]);

        $variantId = (int) DB::table('product_variants')->insertGetId([
            'product_id' => $product->id,
            'variant' => 'Large',
            'sku' => 'INV003-L',
            'price' => 10,
            'stock' => 4,
            'store_id' => $store->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        StockMovement::record([
            'store_id' => $store->id,
            'order_id' => 4242,
            'variant_id' => $variantId,
            'direction' => StockMovement::OUT,
            'quantity' => 3,
            'applied' => true,
            'reason' => StockMovement::REASON_ORDER_PLACE,
        ]);

        $response = $this->actingAs($merchant)->get(route('inventory.history', $product->id));

        $response->assertOk();
        $response->assertSee('An order took 3 units');
        $response->assertSee('Variant: Large');
        $response->assertSee('Order #4242');
    }

    /**
     * A REFUSED DECREMENT IS NOT PRINTED AS A MOVEMENT THAT HAPPENED.
     *
     * `applied = false` is an order that asked and was not served. Printing *"took 3"* about it
     * would be a record of something that did not occur, which is the failure mode the whole record
     * exists to avoid.
     */
    public function test_a_refused_decrement_is_not_printed_as_a_movement(): void
    {
        [$merchant, $store] = $this->makeTenant();
        $product = $this->product($store, 'Refused kettle', 1);

        StockMovement::record([
            'store_id' => $store->id,
            'product_id' => $product->id,
            'direction' => StockMovement::OUT,
            'quantity' => 3,
            'applied' => false,
            'outcome' => 'insufficient',
            'reason' => StockMovement::REASON_ORDER_PLACE,
        ]);

        $response = $this->actingAs($merchant)->get(route('inventory.history', $product->id));

        $response->assertOk();
        $response->assertSee('An order asked for 3 units and the stock was not moved');
        $response->assertDontSee('An order took 3 units');
    }

    /** A CREATION SAYS "set to", NOT "changed from 0" — NULL is not zero. */
    public function test_a_creation_does_not_claim_a_prior_figure_of_zero(): void
    {
        [$merchant, $store] = $this->makeTenant();
        $product = $this->product($store, 'New kettle', 6);

        StockCorrections::record([
            'store_id' => $store->id, 'product_id' => $product->id,
            'quantity_after' => 6,
            'source' => StockCorrections::SOURCE_MERCHANT_FORM,
            'event' => StockCorrections::EVENT_PRODUCT_CREATE,
        ]);

        $response = $this->actingAs($merchant)->get(route('inventory.history', $product->id));

        $response->assertOk();
        $response->assertSee('The figure was set to 6');
        $response->assertDontSee('The figure changed from 0 to 6');
    }

    /** AN IMPORT NAMES ITSELF, which is the whole point of the `source` vocabulary. */
    public function test_an_import_overwrite_names_the_channel_that_did_it(): void
    {
        [$merchant, $store] = $this->makeTenant();
        $product = $this->product($store, 'Imported kettle', 2);

        StockCorrections::record([
            'store_id' => $store->id, 'product_id' => $product->id,
            'quantity_before' => 40, 'quantity_after' => 2,
            'source' => StockCorrections::SOURCE_WOOCOMMERCE_IMPORT,
            'event' => StockCorrections::EVENT_PRODUCT_UPDATE,
            'note' => 'woocommerce:5512',
        ]);

        $response = $this->actingAs($merchant)->get(route('inventory.history', $product->id));

        $response->assertOk();
        $response->assertSee('Written by a WooCommerce import');
        $response->assertSee('woocommerce:5512');
        $response->assertSee('The figure changed from 40 to 2');
    }

    /** THE AUTHORITATIVE FIGURE IS PRINTED ONCE AND LABELLED AS THE ONLY ONE. */
    public function test_the_products_own_figure_is_named_as_the_authoritative_one(): void
    {
        [$merchant, $store] = $this->makeTenant();
        $product = $this->product($store, 'Authoritative kettle', 7);

        $response = $this->actingAs($merchant)->get(route('inventory.history', $product->id));

        $response->assertOk();
        $response->assertSee('Recorded stock right now');
        $response->assertSee('This figure on your product is the only authoritative one.');
        $this->assertStringContainsString('data-ss-history-recorded="' . $product->id . '"',
            $response->getContent(),
            'the authoritative figure has no test seam, so an assertion on the number 7 would be '
            . 'satisfied by any other 7 on the page');
    }

    /**
     * THE SCREEN OPENS IN ARABIC WITH NO ENGLISH LEAKING THROUGH.
     *
     * **THE LOCALE GOES THROUGH THE SESSION, not through `App::setLocale()` in the test body.**
     * `SetLocate` runs on the whole `web` group and re-reads the language every request, so a
     * locale set in a test body is overwritten before the view renders -- and an ABSENCE assertion
     * would then hold against an English page, which is a case passing for the wrong reason.
     * `BackorderPolicyScreenTest` records the same measurement, so the premise is asserted
     * POSITIVELY first.
     */
    public function test_the_screen_renders_in_arabic(): void
    {
        [$merchant, $store] = $this->makeTenant();
        $product = $this->product($store, 'Arabic kettle', 7);

        StockCorrections::record([
            'store_id' => $store->id, 'product_id' => $product->id,
            'quantity_before' => 9, 'quantity_after' => 7,
            'source' => StockCorrections::SOURCE_SHOPIFY_IMPORT,
            'event' => StockCorrections::EVENT_PRODUCT_UPDATE,
        ]);

        $response = $this->actingAs($merchant)
            ->withSession(['LANGUAGE' => 'ar'])
            ->get(route('inventory.history', $product->id));

        $response->assertOk();

        $body = (string) $response->getContent();

        $this->assertStringContainsString('سجل المخزون', $body,
            'the page did not arrive in Arabic, so every assertion below is about an English page '
            . 'and the absence assertion would pass for the wrong reason');
        $this->assertStringContainsString('تغيَّر الرقم من 9 إلى 7', $body,
            'the correction sentence is not translated');
        $this->assertStringContainsString('كتبه استيراد من Shopify', $body,
            'the import source is not translated');
        $this->assertStringNotContainsString('The figure changed from 9 to 7', $body,
            'the English sentence leaked onto the Arabic page');
    }

    /** OPENING THE SCREEN MOVES NO COLUMN AND WRITES NO ROW. */
    public function test_opening_the_screen_changes_nothing(): void
    {
        [$merchant, $store] = $this->makeTenant();
        $product = $this->product($store, 'Untouched kettle', 7);

        $beforeStock = (int) Product::withoutGlobalScopes()->find($product->id)->product_stock;
        $beforeRows = (int) DB::table('stock_corrections')->count();
        $beforeMovements = (int) DB::table('stock_movements')->count();

        $this->actingAs($merchant)->get(route('inventory.history', $product->id))->assertOk();

        $this->assertSame($beforeStock,
            (int) Product::withoutGlobalScopes()->find($product->id)->product_stock,
            'a READ screen moved a stock column');
        $this->assertSame($beforeRows, (int) DB::table('stock_corrections')->count(),
            'a READ screen wrote a correction row');
        $this->assertSame($beforeMovements, (int) DB::table('stock_movements')->count(),
            'a READ screen wrote a movement row');
    }

    /** THE STOCK-LEVELS SCREEN OFFERS THE WAY IN, on no narrower permission. */
    public function test_the_stock_levels_screen_links_to_the_history(): void
    {
        [$merchant, $store] = $this->makeTenant();
        $product = $this->product($store, 'Linked kettle', 7);

        $response = $this->actingAs($merchant)->get(route('inventory.index'));

        $response->assertOk();
        $this->assertStringContainsString('data-ss-history-link="' . $product->id . '"',
            $response->getContent(),
            'the stock-levels screen does not link to the history. A screen nothing links to is a '
            . 'screen no merchant finds, and no census here can ask about one.');
        $response->assertSee(route('inventory.history', $product->id), false);
    }

    // =============================================================================================
    // the structural guarantees
    // =============================================================================================

    /**
     * THE ASSEMBLER COMPUTES NO BALANCE AND NO TOTAL.
     *
     * Comments are stripped first: this class's own docblocks explain at length that there is no
     * `array_sum`, and a naive `str_contains` over the raw file would be satisfied -- or broken --
     * by that prose. CLAUDE.md records eight instances of exactly that.
     */
    public function test_the_assembler_computes_no_balance_and_no_total(): void
    {
        $code = $this->sourceWithoutComments('app/Support/Commerce/StockHistory.php');

        foreach (['array_sum', 'running', '+=', '-=', 'balance'] as $arithmetic) {
            $this->assertStringNotContainsString($arithmetic, $code,
                '`StockHistory` contains `' . $arithmetic . '`. A running total on this screen is '
                . 'the inference D-15 forbids: a merchant would reconcile it against the '
                . 'product\'s own figure and raise a ticket about whichever disagreed.');
        }
    }

    /** THE SCREEN PRINTS NO RUNNING FIGURE EITHER — the same rule, asked of the view. */
    public function test_the_view_prints_no_running_total(): void
    {
        $blade = (string) file_get_contents(base_path('resources/views/inventory/history.blade.php'));

        /* `{{-- --}}` stripped, because this view's own header explains that it prints no balance. */
        $markup = (string) preg_replace('/\{\{--.*?--\}\}/s', '', $blade);

        foreach (['array_sum', '+=', 'running_total'] as $arithmetic) {
            $this->assertStringNotContainsString($arithmetic, $markup,
                'the history view computes `' . $arithmetic . '`. Nothing is computed in a view '
                . 'here: a figure computed in markup is a second source for a quantity a merchant '
                . 'acts on.');
        }
    }

    // =============================================================================================
    // fixtures
    // =============================================================================================

    private function product($store, string $name, int $stock, array $overrides = []): Product
    {
        $product = new Product();
        $product->name = $name;
        $product->slug = \Illuminate\Support\Str::slug($name) . '-' . $store->id;
        $product->track_stock = 1;
        $product->stock_order_status = 'not_allow';
        $product->product_stock = $stock;
        $product->low_stock_threshold = 0;
        $product->price = 10;
        $product->sale_price = 0;
        $product->variant_product = 0;
        $product->status = 1;
        $product->store_id = $store->id;
        $product->created_by = $store->created_by;

        foreach ($overrides as $column => $value) {
            $product->{$column} = $value;
        }

        $product->save();

        return $product->fresh();
    }
}
