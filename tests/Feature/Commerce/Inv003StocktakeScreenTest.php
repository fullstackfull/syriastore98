<?php

namespace Tests\Feature\Commerce;

use App\Http\Controllers\StocktakeController;
use App\Models\Customer;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Services\ProductStockService;
use App\Services\StockCorrections;
use App\Support\Commerce\StocktakeOutcomes;
use App\Support\Help\ContextualHelp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\StripsSourceComments;

/**
 * `INV-003` — THE STOCKTAKE AND ADJUSTMENT JOURNEY: THE ARITHMETIC THE RECORD WAS BUILT FOR.
 * =================================================================================================
 *
 * «الجرد والتسويات» / *stocktakes and adjustments*, §04-B `INV-003`. What shipped first was the
 * RECORD of the absolute writes the product form and the importers already made; this is the path
 * the requirement actually names — one that MOVES `products.product_stock` and
 * `product_variants.stock` by a figure the merchant enters.
 *
 * -------------------------------------------------------------------------------------------------
 * THE FOUR PROPERTIES THIS FILE EXISTS FOR, AND WHY EACH IS INVISIBLE WITHOUT IT
 * -------------------------------------------------------------------------------------------------
 *
 *   1. **A COUNT IS REFUSED WHEN THE FIGURE MOVED, AND THAT IS THE WHOLE DESIGN.** A merchant reads
 *      9, walks to the shelf, counts 7, submits — and if a sale took one unit in between, an
 *      absolute write of 7 puts a SOLD unit back on sale and nobody ever knows. The write is a
 *      conditional delta requiring the column to still hold the figure the screen showed, so the
 *      stale case writes **nothing**. A test that only drove the happy path would pass against the
 *      absolute version, which is why {@see test_a_count_against_a_figure_that_has_moved_writes_nothing}
 *      asserts the raw column as well as the message.
 *
 *   2. **AN ADJUSTMENT IS *NOT* CONDITIONAL, AND THE DIFFERENCE IS DELIBERATE.** *"Two were
 *      damaged"* is true whatever else happened; making it conditional would refuse a correct
 *      write-off because an unrelated sale occurred while the merchant typed. Both directions are
 *      driven, because a single implementation that conditioned both would pass every count test.
 *
 *   3. **THE DOOR WRITES NO STOCK COLUMN.** Both operations go through `ProductStockService`, which
 *      is the file `Inv005ReservationPointTest::DECLARED_STOCK_MUTATORS` already declares as the
 *      engine. CLAUDE.md's measurement is why this is a correctness property and not tidiness:
 *      `Model::query()->decrement()` flushes the model cache and `DB::table()->decrement()` does
 *      **not**, so a figure written raw at the door and read back through Eloquent — route-model
 *      binding included — serves the pre-write row, and under `CACHE_STORE=array` it reads clean
 *      for the rest of the test. Asserted as a source census, because a test driving the door
 *      cannot see which primitive wrote the column.
 *
 *   4. **EVERY REFUSAL IS A 302 WITH A FLASH, SO THE SENTENCE IS THE ONLY DISTINGUISHER.** The
 *      permission gate, the unchosen-operator limb and all eight save refusals answer the same
 *      status, so a status-code assertion proves nothing at all here — and a 302 from a missing row
 *      and a 302 from a gate are the same status and opposite facts. Every refusal below is keyed on
 *      its REASON, and the reasons are asserted mutually distinct.
 *
 * -------------------------------------------------------------------------------------------------
 * THE RAW TABLE IS THE INSTRUMENT FOR EVERY "IT HAPPENED" ASSERTION
 * -------------------------------------------------------------------------------------------------
 *
 * `Product` carries a `StoreScope` and is in NO `scoped_models` list, so the scope adds no predicate
 * for any principal and an Eloquent read in a test body answers against whichever tenant happens to
 * be resolved. `stock_corrections` has no Eloquent model at all. So both are read with
 * `DB::table()`, which is also what keeps a model cache from serving a pre-write row into an
 * assertion — CLAUDE.md records a cart test reporting a store-B row deleted while the table still
 * held it.
 *
 * @see \App\Http\Controllers\StocktakeController
 * @see \App\Services\ProductStockService::applyCountedStock()
 * @see \App\Services\ProductStockService::adjustStock()
 */
class Inv003StocktakeScreenTest extends SecurityTestCase
{
    use RefreshDatabase;
    use StripsSourceComments;

    private const CONTROLLER = 'app/Http/Controllers/StocktakeController.php';

    /** @return array{merchant:User,store:\App\Models\Store} */
    private function merchant(array $permissions = ['Manage Products', 'Edit Products']): array
    {
        /* A DECOY TENANT FIRST, so "their own store" is never "the only store". */
        $decoy = $this->makeMerchant();
        $this->makeStore($decoy);

        [$merchant, $store] = $this->makeTenant();

        foreach ($permissions as $permission) {
            $this->grantPermission(User::find($merchant->id), $permission);
        }

        $merchant = User::find($merchant->id);
        $merchant->current_store = $store->id;
        $merchant->save();

        Cache::forget('admin_details');

        return ['merchant' => User::find($merchant->id), 'store' => $store];
    }

    /** Raw, for the reason `StockHoldScreenTest::product()` gives. */
    private function product(int $storeId, int $stock, bool $variants = false): int
    {
        return DB::table('products')->insertGetId([
            'name' => 'P-' . $this->uniqueFixtureRef(),
            'slug' => 'p-' . $this->uniqueFixtureRef(),
            'price' => 10,
            'track_stock' => 1,
            'product_stock' => $stock,
            'stock_order_status' => 'not_allow',
            'variant_product' => $variants ? 1 : 0,
            'store_id' => $storeId,
            'created_by' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function variant(int $storeId, int $productId, int $stock, string $label = 'Large'): int
    {
        return DB::table('product_variants')->insertGetId([
            'product_id' => $productId,
            'variant' => $label,
            'sku' => 'SKU-' . $this->uniqueFixtureRef(),
            'price' => 10,
            'stock' => $stock,
            'store_id' => $storeId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /** The RAW recorded figure. Never Eloquent: see the class docblock. */
    private function recorded(int $productId): ?int
    {
        $value = DB::table('products')->where('id', $productId)->value('product_stock');

        return $value === null ? null : (int) $value;
    }

    private function variantStock(int $variantId): ?int
    {
        $value = DB::table('product_variants')->where('id', $variantId)->value('stock');

        return $value === null ? null : (int) $value;
    }

    /** @return array<int, array<string, mixed>> */
    private function corrections(int $storeId): array
    {
        return DB::table('stock_corrections')
            ->where('store_id', $storeId)
            ->orderBy('id')
            ->get()
            ->map(static fn ($row): array => (array) $row)
            ->all();
    }

    private function body($response): string
    {
        return (string) preg_replace('/\s+/', ' ', $response->getContent());
    }

    // ═════════════════════════════════════════════════════════════════ THE PREMISES

    /**
     * THE THREE ROUTES, DECLARED ONCE EACH, WITH THE TWO WRITES AS POST.
     *
     * A later declaration of the same method+URI silently REPLACES the earlier one along with its
     * middleware, so "declared once" is a property and not pedantry. And a write reachable by GET is
     * the defect four product-page handlers shipped with: an `<img src>` on any page a signed-in
     * merchant visited flipped a column with no token and no click. A door that moves a sellable
     * total is the last place that may happen.
     */
    public function test_the_three_routes_are_declared_once_with_the_writes_as_posts(): void
    {
        $seen = [];

        foreach (app('router')->getRoutes() as $route) {
            if (! str_starts_with($route->uri(), 'stocktake')) {
                continue;
            }

            foreach ($route->methods() as $method) {
                if ($method === 'HEAD') {
                    continue;
                }

                $key = $method . ' ' . $route->uri();
                $this->assertArrayNotHasKey($key, $seen, $key . ' is declared more than once');
                $seen[$key] = $route->getName();
            }
        }

        ksort($seen);

        $this->assertSame(
            [
                'GET stocktake' => 'stocktake.index',
                'POST stocktake/adjust' => 'stocktake.adjust',
                'POST stocktake/count' => 'stocktake.count',
            ],
            $seen,
            'the stocktake surface is not the three routes this document describes'
        );
    }

    /**
     * BOTH PERMISSION NAMES ARE SEEDED, which is a premise and not a detail.
     *
     * A name absent from `Utility::addNewData()` can be held by no role, so a gate on one is a
     * PERMANENT refusal for everybody including the tenant owner, and it does not present as a 403
     * anybody reports — the control is simply absent from the screen. That shape cost six finance
     * permission names once, and `@permission('Mange User Login')` — a typo seeded in no source in
     * either spelling — hid a control from every principal.
     *
     * **THE FIRST DRAFT OF THIS CASE ASKED THE WRONG INSTRUMENT AND FAILED AGAINST CORRECT CODE,
     * WHICH IS WHY IT IS WORTH KEEPING THIS NOTE.** It asserted
     * `DB::table('permissions')->where('name', …)->exists()` — and under `RefreshDatabase` nothing
     * runs `Utility::addNewData()`, so the table is EMPTY and both names read as unseeded. The
     * failure looked exactly like the real defect it was written to catch. The question *"can a
     * role ever hold this name"* is a question about the SEEDER'S SOURCE, not about the test
     * database, and a reader who had trusted the first version would have gone looking for a
     * missing seeder entry that is right there.
     *
     * Note that `Utility::addNewData()` writes its names with DOUBLE quotes, which is the spelling
     * trap `GatedPermissionNamesAreSeededTest` records a census of 99 false positives falling into.
     * That file already walks the whole first-party tree and will see this controller's gates; this
     * case is the local premise for the two names the claims below rest on.
     */
    public function test_the_premise_that_both_permission_names_are_seeded(): void
    {
        $seeder = (string) file_get_contents(base_path('app/Models/Utility.php'));

        foreach (['Manage Products', 'Edit Products'] as $permission) {
            $this->assertStringContainsString(
                '"' . $permission . '"',
                $seeder,
                $permission . ' is not in Utility::addNewData(), so no role could ever hold it and '
                    . 'the gate would be a permanent refusal for everybody'
            );
        }

        /* AND THE CONTROLLER REALLY GATES ON THOSE TWO AND NOT ON A THIRD NAME NOBODY SEEDS. */
        $source = $this->sourceWithoutComments(base_path(self::CONTROLLER));
        $this->assertStringContainsString("'Manage Products'", $source);
        $this->assertStringContainsString("'Edit Products'", $source);
    }

    /** The record's table is present in this suite, so the correction assertions below mean something. */
    public function test_the_premise_that_the_correction_record_is_installed(): void
    {
        $this->assertTrue(StockCorrections::available());
    }

    // ═════════════════════════════════════════════════════════════════ THE WAY IN

    /**
     * THE STOCK-LEVELS SCREEN LINKS HERE — load-bearing, not decoration.
     *
     * A door nothing links to is a feature nobody can reach. `BusinessTypeRegistry` sat built and
     * doorless for weeks while `PRD-002` read as blocked on an owner decision, and `J62`'s bundle
     * engine shipped with no route at all. This screen is where a merchant who has just read "7"
     * and knows it should be "9" goes.
     */
    public function test_the_stock_levels_screen_links_to_the_stocktake_screen(): void
    {
        ['merchant' => $merchant, 'store' => $store] = $this->merchant();
        $this->product($store->id, 4);

        $body = $this->body($this->actingAs($merchant)->get(route('inventory.index')));

        $this->assertStringContainsString(route('stocktake.index'), $body);
        $this->assertStringContainsString('count the shelf or write off what is gone', $body);
    }

    /**
     * THE HELP SURFACE RESOLVES AND THE BILINGUAL GUIDE HAS THE SECTION.
     *
     * `surfaceForRoute()` compares the route name's FIRST dot-segment, so `stocktake.index` resolves
     * through the `stocktake` key. A new named GET with no entry is a screen whose help button
     * answers nothing, and an entry with no guide section is worse — it points a merchant at an
     * article that does not mention the screen they are on.
     */
    public function test_the_help_surface_resolves_and_the_guide_covers_it_in_both_languages(): void
    {
        $surface = ContextualHelp::surfaceForRoute('stocktake.index');

        $this->assertSame('inventory', $surface);
        /* `articlesForSurface()` returns RESOLVED articles, not ids -- the first draft of this
           case asserted against the id list and failed against a correct map, which is the
           cheapest possible version of reading the instrument before believing it. */
        $this->assertContains(
            'products/stock-and-availability',
            array_column(ContextualHelp::articlesForSurface($surface), 'id'),
            'the stocktake screen resolves to a surface whose articles do not include the stock one'
        );

        $en = file_get_contents(base_path('resources/docs/en/03-products/03-stock-and-availability.md'));
        $ar = file_get_contents(base_path('resources/docs/ar/03-products/03-stock-and-availability.md'));

        $this->assertStringContainsString('Counting the shelf', (string) $en);
        $this->assertStringContainsString('nothing is written', (string) $en);
        $this->assertStringContainsString('جرد الرفّ', (string) $ar);
        $this->assertStringContainsString('لا يُكتب شيء', (string) $ar);
    }

    // ═════════════════════════════════════════════════════════════════ THE SCREEN

    public function test_a_permitted_merchant_sees_their_own_lines_and_not_another_stores(): void
    {
        ['merchant' => $merchant, 'store' => $store] = $this->merchant();
        $mine = $this->product($store->id, 7);

        $stranger = $this->makeMerchant();
        $strangerStore = $this->makeStore($stranger);
        $theirs = $this->product($strangerStore->id, 99);

        $response = $this->actingAs($merchant)->get(route('stocktake.index'));
        $response->assertStatus(200);
        $body = $this->body($response);

        $this->assertStringContainsString(
            (string) DB::table('products')->where('id', $mine)->value('name'),
            $body
        );
        $this->assertStringNotContainsString(
            (string) DB::table('products')->where('id', $theirs)->value('name'),
            $body,
            "another store's product is listed on this merchant's stocktake screen"
        );

        /* THE CHROME IS NOT THE SCREEN. A `<x-app-layout>`-shaped view renders perfect chrome with
           an EMPTY content area at HTTP 200, which a status assertion photographs as success. */
        $this->assertStringContainsString('Make the recorded figure match the shelf', $body);
        $this->assertStringContainsString('name="counted"', $body);
        $this->assertStringContainsString('name="shown"', $body);
    }

    /**
     * A READ-ONLY MERCHANT SEES THE FIGURES AND NO FORMS — and the forms are hidden by the SAME
     * question the handler asks, not by Laratrust's `@permission` directive.
     *
     * `@permission` asks `isAbleTo()` alone, which refuses both the platform operator and a tenant
     * owner holding no Laratrust role; both are admitted by the handler. A view gated that way can
     * show a merchant a read-only screen they are in fact entitled to write on, and the merchant
     * concludes the feature is broken.
     */
    public function test_a_read_only_merchant_sees_the_figures_and_no_forms(): void
    {
        ['merchant' => $merchant, 'store' => $store] = $this->merchant(['Manage Products']);
        $product = $this->product($store->id, 7);

        /* A STAFF MEMBER, not the tenant owner: the owner limb would admit the write regardless,
           which is correct and would make this case vacuous. */
        $staff = $this->makeStaff($merchant);
        $this->grantPermission($staff, 'Manage Products');
        $staff = User::find($staff->id);
        Cache::forget('admin_details');

        $body = $this->body($this->actingAs($staff)->get(route('stocktake.index')));

        $this->assertStringContainsString(
            (string) DB::table('products')->where('id', $product)->value('name'),
            $body
        );
        $this->assertStringNotContainsString('name="counted"', $body, 'a read-only principal was offered the count form');
        $this->assertStringNotContainsString('name="delta"', $body, 'a read-only principal was offered the adjust form');
    }

    public function test_a_merchant_without_the_read_permission_is_refused(): void
    {
        ['merchant' => $merchant, 'store' => $store] = $this->merchant([]);
        $this->product($store->id, 7);

        $staff = $this->makeStaff($merchant);
        Cache::forget('admin_details');

        $response = $this->actingAs($staff)->get(route('stocktake.index'));

        $response->assertRedirect(route('dashboard'));
        $this->assertSame('Permission denied.', session('error'));
    }

    /**
     * THE OPERATOR MUST CHOOSE A STORE FIRST, and the reason is measured: `getCurrentStore()`
     * answers a literal `1` for a `super admin` who has chosen nothing, and store 1 is a real
     * merchant's store. A screen that served it would show one merchant's figures to the operator
     * and invite them to count somebody else's shelf.
     */
    public function test_an_operator_who_has_chosen_no_store_is_refused_rather_than_served_store_one(): void
    {
        $operator = $this->makeMerchant(['type' => 'super admin', 'current_store' => null]);
        Cache::forget('admin_details');

        $response = $this->actingAs(User::find($operator->id))->get(route('stocktake.index'));

        $response->assertRedirect(route('dashboard'));
        $this->assertSame('No store is selected.', session('error'));
    }

    /**
     * **THE OPERATOR WHO *HAS* CHOSEN A STORE IS SERVED IT, AND IS OFFERED THE WRITE FORMS.** The
     * other half of the case above, and the half nothing asserted until the mutation roster asked
     * for it on 2026-12-16.
     *
     * TWO arms of `mutate-inv003-stocktake.py` survived against all 55 cases of this file and its
     * sibling for one reason: **no case drove a principal whom {@see StocktakeController::permits()}
     * admits and `isAbleTo()` alone refuses.** Every merchant above holds a real Laratrust role, so
     * the gate's operator limb could be deleted, and `mayWrite` could be degraded to Laratrust's own
     * `@permission` question, with nothing going red.
     *
     * A PLATFORM OPERATOR IS THAT PRINCIPAL. They hold no Laratrust role at all, so
     * `isAbleTo('Edit Products')` is **false** for the one person who may do anything — which is
     * CLAUDE.md's standing rule that there is no super-admin bypass in this codebase, arriving at
     * the view layer. A screen gated the Laratrust way shows them a read-only page they are in fact
     * entitled to write on, and the operator concludes the feature is broken.
     *
     * **THE FORMS ARE THE ASSERTION, NOT THE STATUS.** A refused request on this surface is a 302
     * and a served one is a 200, but a 200 with the forms hidden is the exact defect being hunted,
     * and only the markup tells those apart.
     */
    public function test_an_operator_who_has_chosen_a_store_is_served_its_lines_and_the_write_forms(): void
    {
        ['store' => $store] = $this->merchant();
        $mine = $this->product($store->id, 7);

        $stranger = $this->makeMerchant();
        $strangerStore = $this->makeStore($stranger);
        $theirs = $this->product($strangerStore->id, 99);

        /* NO `grantPermission()` CALL, AND THAT IS THE POINT: this principal holds no Laratrust
           role, so all three limbs of the gate must admit them on operator status alone. */
        $operator = $this->makeMerchant(['type' => 'super admin', 'current_store' => $store->id]);
        Cache::forget('admin_details');
        $operator = User::find($operator->id);

        $this->assertFalse(
            $operator->isAbleTo(StocktakeController::WRITE_PERMISSION),
            'premise: Laratrust alone must REFUSE the operator, or this case proves nothing'
        );

        $response = $this->actingAs($operator)->get(route('stocktake.index'));
        $response->assertStatus(200);
        $body = $this->body($response);

        $this->assertStringContainsString(
            (string) DB::table('products')->where('id', $mine)->value('name'),
            $body,
            'the operator was not served the lines of the store they chose'
        );
        $this->assertStringNotContainsString(
            (string) DB::table('products')->where('id', $theirs)->value('name'),
            $body,
            "the operator's chosen store leaked another store's product"
        );

        /* `mayWrite` ANSWERED BY `permits()` AND NOT BY `isAbleTo()`: both forms are rendered. */
        $this->assertStringContainsString('name="counted"', $body, 'the operator was offered no count form');
        $this->assertStringContainsString('name="delta"', $body, 'the operator was offered no adjust form');
    }

    /**
     * **A SHOPPER'S SESSION IS NOT A LARATRUST SUBJECT, AND THE HANDLER REFUSES IT ITSELF.**
     *
     * `isAbleTo()` on a `Customer` is a FATAL, so {@see StocktakeController::resolveStore()} tests
     * `instanceof User` before anything else touches the principal.
     *
     * **THE PREMISE IS STATED RATHER THAN ASSUMED, because this case would otherwise be the exact
     * trap CLAUDE.md section 1 records.** The route carries `auth`, which answers on the DEFAULT
     * guard, so over HTTP the middleware normally refuses a shopper before the handler runs and the
     * handler's own check is invisible — *"a handler-level check behind an `abort()`ing middleware
     * is invisible to an HTTP test"*. `actingAs(..., 'customers')` makes `customers` the default
     * guard, which is what carries the request PAST the middleware and puts the handler in the
     * state the limb exists for: a request with a signed-in principal and **no `web` user at all**.
     * That state is the thing being asserted; how the test reaches it is fixture.
     *
     * **WHAT THE MUTANT ACTUALLY ANSWERS IS AN HTTP 500, measured rather than predicted**, and the
     * mechanism is worth a sentence because it is a cross-type id collision. With the limb gone,
     * `$user` is `null` and `getCurrentStore()` runs anyway: it reads
     * `Store::where('created_by', $user->id)` — a CUSTOMER's id against a column holding USER ids —
     * resolves whichever store happens to carry that number, and the gate is then handed `null` for
     * a parameter typed `User $user`, which is a `TypeError`. So the 500 proves the collision as
     * well: had no store matched, the handler would have refused one statement earlier with `No
     * store is selected.`, which is a different sentence from the right one and would have been
     * caught too. Both outcomes are asserted — the status and then the REASON, because every
     * refusal on this surface is a 302 and only the sentence tells two of them apart.
     */
    public function test_a_shoppers_session_is_refused_at_every_door_rather_than_asked_what_it_may_do(): void
    {
        ['store' => $store] = $this->merchant();
        $product = $this->product($store->id, 9);

        $shopper = Customer::create([
            'name' => 'Shopper ' . $this->uniqueFixtureRef(),
            'email' => 'shopper' . $this->uniqueFixtureRef() . '@example.test',
            'password' => bcrypt('irrelevant'),
            'store_id' => $store->id,
            'created_by' => 1,
        ]);

        $this->actingAs($shopper, 'customers');
        $this->assertNull(auth('web')->user(), 'premise: no `web` user is signed in');

        foreach ([
            ['get', route('stocktake.index'), []],
            ['post', route('stocktake.count'), ['product_id' => $product, 'shown' => 9, 'counted' => 1]],
            ['post', route('stocktake.adjust'), ['product_id' => $product, 'delta' => -1, 'reason' => StockCorrections::EVENT_ADJUSTMENT_LOST]],
        ] as [$verb, $path, $payload]) {
            $response = $this->{$verb}($path, $payload);

            $this->assertNotSame(500, $response->getStatusCode(), $path . ' crashed on a shopper session');
            $response->assertRedirect(route('dashboard'));
            $this->assertSame('Permission denied.', session('error'), $path . ' gave a shopper a different answer');
        }

        $this->assertSame(9, $this->recorded($product));
        $this->assertSame([], $this->corrections((int) $store->id));
    }

    // ═════════════════════════════════════════════════════════════════ THE COUNT

    public function test_a_count_sets_the_recorded_figure_to_what_was_counted(): void
    {
        ['merchant' => $merchant, 'store' => $store] = $this->merchant();
        $product = $this->product($store->id, 9);

        $response = $this->actingAs($merchant)->post(route('stocktake.count'), [
            'product_id' => $product,
            'variant_id' => 0,
            'shown' => 9,
            'counted' => 7,
            'note' => 'Counted on Friday',
        ]);

        $response->assertRedirect();
        $this->assertSame(
            StocktakeOutcomes::phrase(StocktakeOutcomes::COUNTED),
            session('success')
        );
        $this->assertSame(7, $this->recorded($product), 'the recorded figure is not what was counted');

        $rows = $this->corrections((int) $store->id);
        $this->assertCount(1, $rows);
        $this->assertSame(StockCorrections::SOURCE_STOCKTAKE, $rows[0]['source']);
        $this->assertSame(StockCorrections::EVENT_STOCKTAKE_COUNT, $rows[0]['event']);
        $this->assertSame(9, (int) $rows[0]['quantity_before']);
        $this->assertSame(7, (int) $rows[0]['quantity_after']);
        $this->assertSame('Counted on Friday', $rows[0]['note']);
        $this->assertSame((int) $merchant->id, (int) $rows[0]['actor_id']);
    }

    /**
     * A COUNT ABOVE THE RECORD IS A COUNT TOO — the direction is not the merchant's to declare.
     *
     * Driven because an implementation that only ever decremented would pass the case above and
     * every refusal case, and would silently refuse a merchant who found more than the record said.
     */
    public function test_a_count_above_the_record_raises_the_figure(): void
    {
        ['merchant' => $merchant, 'store' => $store] = $this->merchant();
        $product = $this->product($store->id, 3);

        $this->actingAs($merchant)->post(route('stocktake.count'), [
            'product_id' => $product,
            'shown' => 3,
            'counted' => 11,
        ]);

        $this->assertSame(11, $this->recorded($product));
    }

    /**
     * **THE PROPERTY THE WHOLE DESIGN TURNS ON.** A sale moved the figure between the screen
     * rendering and the submission, so the count describes a shelf that has since changed and
     * **nothing is written**.
     *
     * The sale is simulated through Eloquent's own `decrement`, which is what
     * `ProductStockService` really uses — a raw `DB::table()->decrement()` here would leave every
     * later Eloquent read serving the pre-sale row and the case would pass for the wrong reason,
     * which is CLAUDE.md's measured hazard arriving inside the fixture.
     *
     * Asserted on the RAW column as well as the message: an absolute `update(['product_stock' => 7])`
     * would answer the same 302 and the same flash key, and only the column says which happened.
     */
    public function test_a_count_against_a_figure_that_has_moved_writes_nothing(): void
    {
        ['merchant' => $merchant, 'store' => $store] = $this->merchant();
        $product = $this->product($store->id, 9);

        /* THE SHELF WAS SHOWN AS 9. A shopper then buys one. */
        Product::query()->whereKey($product)->decrement('product_stock', 1);
        $this->assertSame(8, $this->recorded($product), 'premise: the sale moved the figure');

        $response = $this->actingAs($merchant)->post(route('stocktake.count'), [
            'product_id' => $product,
            'shown' => 9,
            'counted' => 7,
        ]);

        $response->assertRedirect();
        $this->assertSame(
            StocktakeOutcomes::phrase(StocktakeOutcomes::FIGURE_MOVED),
            session('error'),
            'the merchant was not told the figure had moved'
        );
        $this->assertNull(session('success'));

        /* NOT ONE UNIT WRITTEN. A write of 7 here would have resurrected the sold unit. */
        $this->assertSame(8, $this->recorded($product));
        $this->assertSame([], $this->corrections((int) $store->id), 'a refused count wrote a record');
    }

    /**
     * A COUNT THAT AGREED IS A SUCCESS AND IS STILL RECORDED, which is a deliberate choice and the
     * opposite of the obvious one.
     *
     * Nothing was written to the stock column, so the easy reading is that there is nothing to
     * record. But *"the shelf was counted and it agreed"* is exactly the fact the history exists to
     * surface, and recording only the counts that found a discrepancy would make the history
     * understate how carefully a merchant checks their stock — a merchant asking "when did I last
     * count this?" would be told "never" about a shelf they count weekly.
     */
    public function test_a_count_that_agrees_is_a_success_and_is_recorded_as_one(): void
    {
        ['merchant' => $merchant, 'store' => $store] = $this->merchant();
        $product = $this->product($store->id, 5);

        $this->actingAs($merchant)->post(route('stocktake.count'), [
            'product_id' => $product,
            'shown' => 5,
            'counted' => 5,
        ]);

        $this->assertSame(
            StocktakeOutcomes::phrase(StocktakeOutcomes::UNCHANGED),
            session('success')
        );
        $this->assertSame(5, $this->recorded($product));

        $rows = $this->corrections((int) $store->id);
        $this->assertCount(1, $rows);
        $this->assertSame(5, (int) $rows[0]['quantity_before']);
        $this->assertSame(5, (int) $rows[0]['quantity_after']);
        $this->assertSame(StockCorrections::EVENT_STOCKTAKE_COUNT, $rows[0]['event']);
    }

    /**
     * **A COUNT THAT AGREES WITH THE FIGURE THE SCREEN SHOWED, AGAINST A ROW THAT HAS SINCE MOVED,
     * IS NOT "UNCHANGED".** The case above and
     * {@see test_a_count_against_a_figure_that_has_moved_writes_nothing} between them leave exactly
     * this hole, and a mutation roster found it on 2026-12-16.
     *
     * The service's zero-delta branch has **nothing to make conditional** — there is no write whose
     * predicate could refuse — so it asks the premise as a plain READ. Replacing that read with
     * `true` survived all 55 cases of this file and its sibling: the case above counts 5 against a
     * row still holding 5, where the read answers `true` anyway, and the moved-figure case counts
     * 7 against 9, where the delta is not zero and the branch is never entered.
     *
     * **WHY IT MATTERS AND WHY IT IS INVISIBLE WITHOUT THIS CASE.** *"Your count agrees with the
     * record"* and *"your count agrees with a record that has since changed"* are different facts
     * and the merchant acts differently on each. With the premise read gone, the second one is
     * announced as the first — a GREEN flash, and a `stock_corrections` row stating `9 -> 9` about
     * a row that holds 8, which is a false fact written into the ledger that answers *"why is this
     * 8 and not 9"*.
     */
    public function test_a_count_that_agrees_with_a_figure_that_has_since_moved_is_not_reported_unchanged(): void
    {
        ['merchant' => $merchant, 'store' => $store] = $this->merchant();
        $product = $this->product($store->id, 9);

        /* THE SHELF WAS SHOWN AS 9 AND THE MERCHANT COUNTED 9. A shopper bought one meanwhile, so
           the count is a true statement about a shelf the record no longer describes. */
        Product::query()->whereKey($product)->decrement('product_stock', 1);
        $this->assertSame(8, $this->recorded($product), 'premise: the sale moved the figure');

        $response = $this->actingAs($merchant)->post(route('stocktake.count'), [
            'product_id' => $product,
            'shown' => 9,
            'counted' => 9,
        ]);

        $response->assertRedirect();
        $this->assertSame(
            StocktakeOutcomes::phrase(StocktakeOutcomes::FIGURE_MOVED),
            session('error'),
            'an agreeing count was published as UNCHANGED against a record that had moved'
        );
        $this->assertNull(session('success'));
        $this->assertSame(8, $this->recorded($product));
        $this->assertSame(
            [],
            $this->corrections((int) $store->id),
            'a count the door refused was still written into the correction record'
        );
    }

    /**
     * A COUNT OF ZERO IS A STATEMENT AND IS ACCEPTED; a NEGATIVE one is not a count at all.
     *
     * The distinction is why the service does not reuse `normaliseQuantity()`, which refuses zero
     * because for a quantity of units MOVING zero means "nothing to do".
     */
    public function test_a_count_of_zero_is_accepted_and_a_negative_count_is_refused(): void
    {
        ['merchant' => $merchant, 'store' => $store] = $this->merchant();

        $empty = $this->product($store->id, 4);
        $this->actingAs($merchant)->post(route('stocktake.count'), [
            'product_id' => $empty, 'shown' => 4, 'counted' => 0,
        ]);
        $this->assertSame(0, $this->recorded($empty), 'a count of zero was not accepted');

        $other = $this->product($store->id, 4);
        $this->actingAs($merchant)->post(route('stocktake.count'), [
            'product_id' => $other, 'shown' => 4, 'counted' => -3,
        ]);
        $this->assertSame(
            StocktakeOutcomes::phrase(StocktakeOutcomes::NO_COUNT),
            session('error')
        );
        $this->assertSame(4, $this->recorded($other), 'a negative count was written');
    }

    // ═════════════════════════════════════════════════════════════════ THE ADJUSTMENT

    public function test_an_adjustment_removes_units_and_records_the_reason_the_merchant_chose(): void
    {
        ['merchant' => $merchant, 'store' => $store] = $this->merchant();
        $product = $this->product($store->id, 10);

        $response = $this->actingAs($merchant)->post(route('stocktake.adjust'), [
            'product_id' => $product,
            'delta' => -2,
            'reason' => StockCorrections::EVENT_ADJUSTMENT_DAMAGED,
            'note' => 'Dropped a crate',
        ]);

        $response->assertRedirect();
        $this->assertSame(
            StocktakeOutcomes::phrase(StocktakeOutcomes::ADJUSTED),
            session('success')
        );
        $this->assertSame(8, $this->recorded($product));

        $rows = $this->corrections((int) $store->id);
        $this->assertCount(1, $rows);
        $this->assertSame(StockCorrections::EVENT_ADJUSTMENT_DAMAGED, $rows[0]['event']);
        $this->assertSame(10, (int) $rows[0]['quantity_before']);
        $this->assertSame(8, (int) $rows[0]['quantity_after']);
        $this->assertSame('Dropped a crate', $rows[0]['note']);
    }

    public function test_an_adjustment_adds_units_when_more_were_found(): void
    {
        ['merchant' => $merchant, 'store' => $store] = $this->merchant();
        $product = $this->product($store->id, 2);

        $this->actingAs($merchant)->post(route('stocktake.adjust'), [
            'product_id' => $product,
            'delta' => 3,
            'reason' => StockCorrections::EVENT_ADJUSTMENT_FOUND,
        ]);

        $this->assertSame(5, $this->recorded($product));
        $this->assertSame(
            StockCorrections::EVENT_ADJUSTMENT_FOUND,
            $this->corrections((int) $store->id)[0]['event']
        );
    }

    /**
     * **AN ADJUSTMENT IS NOT CONDITIONAL ON THE FIGURE THE SCREEN SHOWED** — the second half of the
     * design, and the half a single conditional implementation would have broken silently.
     *
     * *"Two were damaged"* is true whatever else happened. If this were conditional like a count,
     * a correct write-off would be refused because an unrelated sale occurred while the merchant
     * typed, and the merchant would have no idea why.
     */
    public function test_an_adjustment_still_applies_when_a_sale_moved_the_figure(): void
    {
        ['merchant' => $merchant, 'store' => $store] = $this->merchant();
        $product = $this->product($store->id, 10);

        Product::query()->whereKey($product)->decrement('product_stock', 4);
        $this->assertSame(6, $this->recorded($product), 'premise: the sale moved the figure');

        $this->actingAs($merchant)->post(route('stocktake.adjust'), [
            'product_id' => $product,
            'delta' => -2,
            'reason' => StockCorrections::EVENT_ADJUSTMENT_LOST,
        ]);

        $this->assertSame(
            StocktakeOutcomes::phrase(StocktakeOutcomes::ADJUSTED),
            session('success'),
            'an adjustment was refused because an unrelated sale had happened'
        );
        $this->assertSame(4, $this->recorded($product));
    }

    /**
     * **THE SAME PROPERTY WHERE IT IS ACTUALLY OBSERVABLE: THE LOADED MODEL IS STALE AND THE WRITE
     * STILL LANDS.** Driven at the service because it cannot be driven over HTTP, and saying so is
     * better than an arm that looks covered.
     *
     * The case above moves the figure BEFORE the request, and
     * {@see StocktakeController::line()} then loads the product FRESH — so by the time
     * {@see ProductStockService::adjustStock()} reads `$model->product_stock` it already holds the
     * post-sale figure, and an optimistic predicate built from that attribute would match. The
     * window the predicate's absence actually protects opens INSIDE one request: the door loads the
     * line, a shopper's checkout takes a unit, and the write goes out against an attribute that is
     * now a microsecond out of date. A Feature test cannot interleave two requests, so this one
     * reproduces the state directly and asserts the premise in both halves before driving anything.
     *
     * **THE MUTATION THIS EXISTS FOR IS THE 'MAKE THEM CONSISTENT' EDIT**, which is the single most
     * likely future change to this file: a reader who has just understood why a COUNT carries
     * `where($column, $expectedUnits)` will reach for the same predicate here, and every count test
     * and every settled-figure adjustment test would still pass. What breaks is a correct write-off
     * refused for a reason the merchant cannot see.
     */
    public function test_an_adjustment_applies_against_the_row_even_when_the_loaded_model_is_stale(): void
    {
        ['store' => $store] = $this->merchant();
        $product = $this->product($store->id, 10);

        /* WHAT THE DOOR LOADED. Eloquent, because that is what `line()` uses. */
        $loaded = Product::query()->whereKey($product)->first();

        /* THE SALE, AFTER THE LOAD. Eloquent's own `decrement` for CLAUDE.md's measured reason: a
           raw `DB::table()->decrement()` would leave later Eloquent reads serving the pre-sale row
           and this case would pass for the wrong reason. */
        Product::query()->whereKey($product)->decrement('product_stock', 4);

        $this->assertSame(10, (int) $loaded->product_stock, 'premise: the loaded model is stale');
        $this->assertSame(6, $this->recorded($product), 'premise: the row moved under it');

        $result = app(ProductStockService::class)->adjustStock($loaded, -2);

        $this->assertTrue($result['applied'], 'a write-off was refused because the loaded model was stale');
        $this->assertSame(ProductStockService::APPLIED, $result['reason']);
        $this->assertSame(4, $this->recorded($product));
    }

    public function test_removing_more_units_than_are_recorded_is_refused_and_writes_nothing(): void
    {
        ['merchant' => $merchant, 'store' => $store] = $this->merchant();
        $product = $this->product($store->id, 3);

        $this->actingAs($merchant)->post(route('stocktake.adjust'), [
            'product_id' => $product,
            'delta' => -5,
            'reason' => StockCorrections::EVENT_ADJUSTMENT_DAMAGED,
        ]);

        $this->assertSame(
            StocktakeOutcomes::phrase(StocktakeOutcomes::NOT_ENOUGH_TO_REMOVE),
            session('error')
        );
        $this->assertSame(3, $this->recorded($product), 'the figure was driven below what was recorded');
        $this->assertSame([], $this->corrections((int) $store->id));
    }

    /**
     * A MERCHANT CANNOT FILE THEIR OWN EDIT UNDER ANOTHER DOOR'S EVENT.
     *
     * `StockCorrections::EVENTS` serves every writer; `ADJUSTMENT_EVENTS` is the five this door
     * offers. Without the narrowing a merchant could post `product_update` and make their own
     * write-off read, in their own history, as something the product form did — which is a false
     * fact in the record that answers *"why is this 7 and not 9"*.
     */
    public function test_an_event_outside_the_doors_own_five_is_refused(): void
    {
        ['merchant' => $merchant, 'store' => $store] = $this->merchant();
        $product = $this->product($store->id, 10);

        foreach ([StockCorrections::EVENT_PRODUCT_UPDATE, StockCorrections::EVENT_STOCKTAKE_COUNT, 'not-a-reason', ''] as $event) {
            $this->actingAs($merchant)->post(route('stocktake.adjust'), [
                'product_id' => $product,
                'delta' => -1,
                'reason' => $event,
            ]);

            $this->assertSame(
                StocktakeOutcomes::phrase(StocktakeOutcomes::NO_REASON),
                session('error'),
                'the event "' . $event . '" was accepted at the adjustment door'
            );
        }

        $this->assertSame(10, $this->recorded($product));
        $this->assertSame([], $this->corrections((int) $store->id));
    }

    public function test_an_adjustment_of_zero_is_refused(): void
    {
        ['merchant' => $merchant, 'store' => $store] = $this->merchant();
        $product = $this->product($store->id, 6);

        $this->actingAs($merchant)->post(route('stocktake.adjust'), [
            'product_id' => $product,
            'delta' => 0,
            'reason' => StockCorrections::EVENT_ADJUSTMENT_OTHER,
        ]);

        $this->assertSame(
            StocktakeOutcomes::phrase(StocktakeOutcomes::NO_DELTA),
            session('error')
        );
        $this->assertSame(6, $this->recorded($product));

        /* AND NO ROW. The harm a zero delta does is not to the figure -- it cannot move one -- but
           to the record: a correction stating `6 -> 6` under an adjustment reason claims the
           merchant declared two units lost and found nothing, which is a false fact in the ledger
           that answers "why is this 6". The figure assertion above cannot see it. */
        $this->assertSame(
            [],
            $this->corrections((int) $store->id),
            'a refused zero adjustment wrote a correction row stating no change'
        );
    }

    // ═════════════════════════════════════════════════════════════════ VARIANTS

    /**
     * A VARIANT IS COUNTED AGAINST ITS OWN COLUMN AND NOT ITS PARENT'S.
     *
     * A matrix product SELLS from `product_variants.stock`; the parent's `products.product_stock` is
     * a different figure about a different thing. The `INV-003` record found exactly this gap —
     * `product_variants.stock` was written by four doors and recorded by none — so a screen that
     * offered the operation on the parent only would be unable to correct the number a shopper
     * actually buys against.
     */
    public function test_a_variant_count_moves_the_variants_own_column_and_leaves_the_parents_alone(): void
    {
        ['merchant' => $merchant, 'store' => $store] = $this->merchant();
        $product = $this->product($store->id, 50, true);
        $variant = $this->variant($store->id, $product, 8);

        $this->actingAs($merchant)->post(route('stocktake.count'), [
            'product_id' => $product,
            'variant_id' => $variant,
            'shown' => 8,
            'counted' => 6,
        ]);

        $this->assertSame(
            StocktakeOutcomes::phrase(StocktakeOutcomes::COUNTED),
            session('success')
        );
        $this->assertSame(6, $this->variantStock($variant));
        $this->assertSame(50, $this->recorded($product), "the parent's own figure was changed by a variant count");

        $rows = $this->corrections((int) $store->id);
        $this->assertCount(1, $rows);
        $this->assertSame($product, (int) $rows[0]['product_id']);
        $this->assertSame($variant, (int) $rows[0]['variant_id'], 'the variant count was filed under the product');
    }

    /** Another product's variant id cannot be written under this product. */
    public function test_a_variant_of_another_product_is_refused(): void
    {
        ['merchant' => $merchant, 'store' => $store] = $this->merchant();
        $product = $this->product($store->id, 10, true);
        $other = $this->product($store->id, 10, true);
        $otherVariant = $this->variant($store->id, $other, 4);

        $this->actingAs($merchant)->post(route('stocktake.count'), [
            'product_id' => $product,
            'variant_id' => $otherVariant,
            'shown' => 4,
            'counted' => 1,
        ]);

        $this->assertSame(
            StocktakeOutcomes::phrase(StocktakeOutcomes::UNKNOWN_VARIANT),
            session('error')
        );
        $this->assertSame(4, $this->variantStock($otherVariant));
    }

    /**
     * A LEGACY VARIANT WITH NO `store_id` IS LISTED AND COUNTABLE, AND THIS IS THE HALF A
     * TENANCY REVIEW WILL WANT TO DELETE.
     *
     * `product_variants.store_id` is nullable and only the merchant product form fills it, so an
     * imported or legacy variant of the merchant's OWN product carries NULL. Neither variant read
     * on this screen names that column: the parent product is store-checked first and the variant
     * is keyed on `product_id`, which is the whole ownership proof. Keying on the nullable column
     * instead would read as the safer choice and would make such a variant impossible to count or
     * write off -- a figure the merchant can see on the stock screen and never correct.
     *
     * The premise is asserted rather than assumed, because the argument is worthless if the column
     * turns out to be `NOT NULL`: this fixture inserts an explicit NULL and the insert would throw.
     *
     * The companion refusals are {@see self::test_a_variant_of_another_product_is_refused} and
     * {@see self::test_another_stores_variant_is_not_reachable_through_its_own_product}, which are
     * what actually confine this read.
     */
    public function test_a_legacy_variant_with_no_store_id_is_still_countable(): void
    {
        ['merchant' => $merchant, 'store' => $store] = $this->merchant();
        $product = $this->product($store->id, 10, true);

        $legacy = DB::table('product_variants')->insertGetId([
            'product_id' => $product,
            'variant' => 'Legacy',
            'sku' => 'SKU-' . $this->uniqueFixtureRef(),
            'price' => 10,
            'stock' => 4,
            'store_id' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->assertNull(
            DB::table('product_variants')->where('id', $legacy)->value('store_id'),
            'THE PREMISE: `product_variants.store_id` accepted a NULL, so the nullable-column '
            . 'argument in StocktakeController::line() still describes this schema.'
        );

        // It is on the screen at all -- the list read is what would have dropped it.
        $screen = $this->actingAs($merchant)->get(route('stocktake.index'));
        $screen->assertOk();
        $this->assertStringContainsString('Legacy', $this->body($screen));

        // And the write path accepts it, which is the read in `line()`.
        $this->actingAs($merchant)->post(route('stocktake.count'), [
            'product_id' => $product,
            'variant_id' => $legacy,
            'shown' => 4,
            'counted' => 7,
        ]);

        $this->assertSame(
            StocktakeOutcomes::phrase(StocktakeOutcomes::COUNTED),
            session('success'),
            'a legacy variant of the merchant\'s own product was refused a count'
        );
        $this->assertSame(7, $this->variantStock($legacy));
        $this->assertSame(10, $this->recorded($product), "the parent's column moved");
    }

    // ═════════════════════════════════════════════════════════════════ TENANCY

    /**
     * ANOTHER STORE'S VARIANT IS UNREACHABLE EVEN THOUGH NEITHER VARIANT READ NAMES `store_id`.
     *
     * This is the assertion that earns the predicate's absence. The refusal arrives from the
     * PARENT product's comparison, one statement earlier, so the sentence is the foreign-product
     * one and not the unknown-variant one -- and the sentence is what is asserted, because both
     * are 302 with a flash and a status can say neither.
     */
    public function test_another_stores_variant_is_not_reachable_through_its_own_product(): void
    {
        ['merchant' => $merchant] = $this->merchant();

        $stranger = $this->makeMerchant();
        $strangerStore = $this->makeStore($stranger);
        $theirProduct = $this->product($strangerStore->id, 10, true);
        $theirVariant = $this->variant($strangerStore->id, $theirProduct, 5);

        $this->actingAs($merchant)->post(route('stocktake.count'), [
            'product_id' => $theirProduct,
            'variant_id' => $theirVariant,
            'shown' => 5,
            'counted' => 1,
        ]);

        $this->assertSame(
            StocktakeOutcomes::phrase(StocktakeOutcomes::FOREIGN_PRODUCT),
            session('error'),
            'the refusal did not come from the parent comparison, which is the only control here'
        );
        $this->assertSame(5, $this->variantStock($theirVariant));
        $this->assertSame([], $this->corrections((int) $strangerStore->id));
    }


    /**
     * ANOTHER STORE'S PRODUCT AND A PRODUCT THAT DOES NOT EXIST ARE DIFFERENT SENTENCES.
     *
     * Both answer 302 with a flash, so the status can say neither — and the lookup is deliberately
     * UNFILTERED with the comparison as the control precisely so the two can be told apart. A
     * `where('store_id', …)` on the read would collapse them into one answer and send a merchant
     * chasing a stale link to the conclusion that their own product has been deleted.
     *
     * The important half is the table: neither request may touch a column.
     */
    public function test_a_foreign_product_and_a_missing_product_are_different_sentences(): void
    {
        ['merchant' => $merchant, 'store' => $store] = $this->merchant();

        $stranger = $this->makeMerchant();
        $strangerStore = $this->makeStore($stranger);
        $theirs = $this->product($strangerStore->id, 40);

        $this->actingAs($merchant)->post(route('stocktake.count'), [
            'product_id' => $theirs, 'shown' => 40, 'counted' => 1,
        ]);
        $foreign = session('error');

        $this->actingAs($merchant)->post(route('stocktake.count'), [
            'product_id' => 99000777, 'shown' => 40, 'counted' => 1,
        ]);
        $missing = session('error');

        $this->assertSame(StocktakeOutcomes::phrase(StocktakeOutcomes::FOREIGN_PRODUCT), $foreign);
        $this->assertSame(StocktakeOutcomes::phrase(StocktakeOutcomes::UNKNOWN_PRODUCT), $missing);
        $this->assertNotSame($foreign, $missing, 'two opposite facts share one sentence');

        $this->assertSame(40, $this->recorded($theirs), "another store's figure was changed");
        $this->assertSame([], $this->corrections((int) $strangerStore->id));
        $this->assertSame([], $this->corrections((int) $store->id));
    }

    /** The adjustment door is confined by the same predicate, asserted separately. */
    public function test_another_stores_product_cannot_be_adjusted(): void
    {
        ['merchant' => $merchant] = $this->merchant();

        $stranger = $this->makeMerchant();
        $strangerStore = $this->makeStore($stranger);
        $theirs = $this->product($strangerStore->id, 40);

        $this->actingAs($merchant)->post(route('stocktake.adjust'), [
            'product_id' => $theirs,
            'delta' => -40,
            'reason' => StockCorrections::EVENT_ADJUSTMENT_LOST,
        ]);

        $this->assertSame(StocktakeOutcomes::phrase(StocktakeOutcomes::FOREIGN_PRODUCT), session('error'));
        $this->assertSame(40, $this->recorded($theirs));
    }

    /**
     * A WRITE PERMISSION IS REQUIRED FOR BOTH POSTS, and reading is not enough.
     *
     * `Manage Products` is what the stock-levels screen this one is reached from already asks for,
     * so without the pair a merchant who may LOOK at their figures could move them.
     */
    public function test_the_read_permission_alone_cannot_count_or_adjust(): void
    {
        ['merchant' => $merchant, 'store' => $store] = $this->merchant(['Manage Products']);
        $product = $this->product($store->id, 9);

        $staff = $this->makeStaff($merchant);
        $this->grantPermission($staff, 'Manage Products');
        $staff = User::find($staff->id);
        Cache::forget('admin_details');

        foreach ([
            route('stocktake.count') => ['product_id' => $product, 'shown' => 9, 'counted' => 1],
            route('stocktake.adjust') => ['product_id' => $product, 'delta' => -1, 'reason' => StockCorrections::EVENT_ADJUSTMENT_LOST],
        ] as $path => $payload) {
            $response = $this->actingAs($staff)->post($path, $payload);

            $response->assertRedirect(route('dashboard'));
            $this->assertSame('Permission denied.', session('error'), $path . ' admitted a read-only principal');
        }

        $this->assertSame(9, $this->recorded($product));
        $this->assertSame([], $this->corrections((int) $store->id));
    }

    // ═════════════════════════════════════════════════════════════════ HOSTILE SHAPES

    /**
     * A HOSTILE PARAMETER SHAPE IS A REFUSAL, NEVER A 500 AND NEVER A WRITE.
     *
     * `?counted[]=1` makes the input an ARRAY and `(string)` on an array raises rather than casting,
     * so an unguarded cast would be an HTTP 500 where a refusal belongs. Driven as a loop because
     * each of these reaches a different guard.
     */
    public function test_hostile_shapes_are_refused_rather_than_crashing(): void
    {
        ['merchant' => $merchant, 'store' => $store] = $this->merchant();
        $product = $this->product($store->id, 9);

        $shapes = [
            ['product_id' => ['x'], 'shown' => 9, 'counted' => 1],
            ['product_id' => $product, 'shown' => ['9'], 'counted' => 1],
            ['product_id' => $product, 'shown' => 9, 'counted' => ['1']],
            ['product_id' => $product, 'shown' => 9, 'counted' => '3abc'],
            ['product_id' => $product, 'shown' => 'nine', 'counted' => 1],
            ['product_id' => $product, 'variant_id' => ['x'], 'shown' => 9, 'counted' => 1],
            ['product_id' => $product, 'shown' => 9, 'counted' => 1, 'note' => ['x']],
            ['product_id' => 0, 'shown' => 9, 'counted' => 1],
            ['product_id' => -4, 'shown' => 9, 'counted' => 1],
        ];

        foreach ($shapes as $payload) {
            $response = $this->actingAs($merchant)->post(route('stocktake.count'), $payload);

            $this->assertNotSame(500, $response->getStatusCode(), json_encode($payload) . ' crashed');
            $response->assertRedirect();
        }

        /* THE ONE SHAPE THAT IS *NOT* A REFUSAL IS THE ARRAY NOTE: it decides nothing, so it is
           dropped and the count succeeds. Asserted separately so the loop above cannot hide it. */
        $this->assertSame(1, $this->recorded($product), 'an array note refused a request that had a usable count');

        $hostileAdjust = [
            ['product_id' => $product, 'delta' => ['1'], 'reason' => StockCorrections::EVENT_ADJUSTMENT_LOST],
            ['product_id' => $product, 'delta' => 'two', 'reason' => StockCorrections::EVENT_ADJUSTMENT_LOST],
            ['product_id' => $product, 'delta' => -1, 'reason' => ['damaged']],
        ];

        foreach ($hostileAdjust as $payload) {
            $response = $this->actingAs($merchant)->post(route('stocktake.adjust'), $payload);

            $this->assertNotSame(500, $response->getStatusCode(), json_encode($payload) . ' crashed');
            $response->assertRedirect();
        }
    }

    // ═════════════════════════════════════════════════════════════════ SOURCE CENSUSES

    /**
     * THE DOOR WRITES NO STOCK COLUMN AND OPENS NO TRANSACTION.
     *
     * **ASSERTED AS AN ABSENCE OVER SOURCE BECAUSE A TEST DRIVING THE DOOR CANNOT SEE WHICH
     * PRIMITIVE WROTE THE COLUMN.** A `DB::table('products')->update([...])` here would answer the
     * same 302 and the same flash and leave every later Eloquent read — route-model binding
     * included — serving the pre-write row; under `CACHE_STORE=array` that reads clean for the rest
     * of the test, which is CLAUDE.md's measured false reading.
     *
     * The safe set is enumerated rather than the dangerous one: the controller may name
     * `applyCountedStock` and `adjustStock` and nothing else that writes stock.
     */
    public function test_the_door_writes_no_stock_column_and_opens_no_transaction(): void
    {
        $source = $this->sourceWithoutComments(base_path(self::CONTROLLER));

        foreach ([
            "decrement('product_stock'",
            "increment('product_stock'",
            "decrement('stock'",
            "increment('stock'",
            "'product_stock' =>",
            "'stock' =>",
            '->product_stock =',
            'DB::transaction',
            'beginTransaction',
            'lockForUpdate',
        ] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $source,
                'the controller names ' . $forbidden . '. Every stock write belongs to '
                    . 'ProductStockService, which is the file DECLARED_STOCK_MUTATORS names as the '
                    . 'engine and the only one whose writes flush the model cache.');
        }

        /* AND IT REALLY CALLS THE TWO PRIMITIVES, so this is a statement about WHERE the write
           lives rather than about there being none. */
        foreach (['applyCountedStock(', 'adjustStock('] as $required) {
            $this->assertStringContainsString($required, $source);
        }

        /* THE ENGINE STILL WRITES THROUGH ELOQUENT. `Model::query()` returns the caching package's
           CachedBuilder, which invalidates on its own write methods; `DB::table()` never reaches the
           model layer. Measured both ways in CLAUDE.md. */
        $engine = $this->sourceWithoutComments(base_path('app/Services/ProductStockService.php'));
        $this->assertStringNotContainsString("DB::table('products')", $engine);
        $this->assertStringNotContainsString("DB::table('product_variants')", $engine);
    }

    /**
     * ONE REFUSAL VOCABULARY, AND THE DOOR SPELLS NOTHING OUT.
     *
     * The same lesson this lane paid for at the reserved-stock doors: two release handlers written
     * a day apart spelled one refusal two different ways, so a merchant's phone and their browser
     * described the same refusal differently — which is worse than either describing it badly,
     * because the merchant concludes one of the two is broken.
     */
    public function test_the_refusal_vocabulary_has_one_source(): void
    {
        $source = $this->sourceWithoutComments(base_path(self::CONTROLLER));

        foreach ([
            StocktakeOutcomes::COUNTED,
            StocktakeOutcomes::ADJUSTED,
            StocktakeOutcomes::UNCHANGED,
            StocktakeOutcomes::FIGURE_MOVED,
            StocktakeOutcomes::UNKNOWN_PRODUCT,
            StocktakeOutcomes::FOREIGN_PRODUCT,
            StocktakeOutcomes::UNKNOWN_VARIANT,
            StocktakeOutcomes::NO_COUNT,
            StocktakeOutcomes::NO_DELTA,
            StocktakeOutcomes::NOT_ENOUGH_TO_REMOVE,
            StocktakeOutcomes::NO_REASON,
        ] as $outcome) {
            $sentence = StocktakeOutcomes::phrase($outcome);

            $this->assertStringNotContainsString($sentence, $source,
                'the door spells out "' . $sentence . '" instead of reading the one vocabulary');
        }

        $this->assertStringContainsString('StocktakeOutcomes::phrase(', $source);
    }

    /**
     * ELEVEN OUTCOMES, ELEVEN DISTINCT SENTENCES — asserted because every one of them arrives as
     * the same 302 with the same two flash keys, so the sentence is the only thing a merchant has.
     *
     * The pair a reader would expect to collapse and must not is {@see StocktakeOutcomes::FIGURE_MOVED}
     * against {@see StocktakeOutcomes::NOT_ENOUGH_TO_REMOVE}: the first means *count again*, the
     * second means *you are wrong about what you have*.
     */
    public function test_every_outcome_has_its_own_sentence(): void
    {
        $outcomes = [
            StocktakeOutcomes::COUNTED, StocktakeOutcomes::ADJUSTED, StocktakeOutcomes::UNCHANGED,
            StocktakeOutcomes::FIGURE_MOVED, StocktakeOutcomes::UNKNOWN_PRODUCT,
            StocktakeOutcomes::FOREIGN_PRODUCT, StocktakeOutcomes::UNKNOWN_VARIANT,
            StocktakeOutcomes::NO_COUNT, StocktakeOutcomes::NO_DELTA,
            StocktakeOutcomes::NOT_ENOUGH_TO_REMOVE, StocktakeOutcomes::NO_REASON,
        ];

        $sentences = [];

        foreach ($outcomes as $outcome) {
            $sentence = StocktakeOutcomes::phrase($outcome);
            $this->assertNotSame('', $sentence);
            $this->assertNotSame(
                StocktakeOutcomes::phrase('an-outcome-this-file-has-never-heard-of'),
                $sentence,
                $outcome . ' falls through to the default sentence'
            );
            $sentences[$outcome] = $sentence;
        }

        $this->assertCount(
            count($sentences),
            array_unique(array_values($sentences)),
            'two outcomes share a sentence, and since every one is a 302 with a flash the merchant '
                . 'cannot tell them apart at all: ' . json_encode($sentences)
        );

        /* THE SUCCESS SET, STATED. `UNCHANGED` is a success and `FIGURE_MOVED` is not: both wrote
           no row, and only one did the job the merchant came to do. */
        foreach ([StocktakeOutcomes::COUNTED, StocktakeOutcomes::ADJUSTED, StocktakeOutcomes::UNCHANGED] as $ok) {
            $this->assertTrue(StocktakeOutcomes::isSuccess($ok), $ok . ' should read as a success');
        }

        foreach ([StocktakeOutcomes::FIGURE_MOVED, StocktakeOutcomes::NOT_ENOUGH_TO_REMOVE, StocktakeOutcomes::NO_REASON] as $bad) {
            $this->assertFalse(StocktakeOutcomes::isSuccess($bad), $bad . ' should not read as a success');
        }
    }

    /**
     * THE RECORD'S VOCABULARY IS DEFAULT-DENIAL AND THE NEW WORDS ARE IN IT.
     *
     * `StockCorrections::record()` refuses an unknown source or event rather than coercing it into a
     * neighbouring one, so a door writing a word that is not declared writes NOTHING and logs. That
     * is the failure this premise catches: the screen would work, the figure would move, and the
     * history would be silently empty.
     */
    public function test_the_new_source_and_events_are_declared_in_the_records_vocabulary(): void
    {
        $this->assertContains(StockCorrections::SOURCE_STOCKTAKE, StockCorrections::SOURCES);
        $this->assertContains(StockCorrections::EVENT_STOCKTAKE_COUNT, StockCorrections::EVENTS);

        foreach (StockCorrections::ADJUSTMENT_EVENTS as $event) {
            $this->assertContains($event, StockCorrections::EVENTS, $event . ' is not a declared event');
        }

        /* AND THE DOOR'S FIVE ARE NARROWER THAN THE RECORD'S TEN. */
        $this->assertNotContains(StockCorrections::EVENT_PRODUCT_UPDATE, StockCorrections::ADJUSTMENT_EVENTS);
        $this->assertNotContains(StockCorrections::EVENT_STOCKTAKE_COUNT, StockCorrections::ADJUSTMENT_EVENTS);
        $this->assertCount(5, StockCorrections::ADJUSTMENT_EVENTS);
    }

    /**
     * NO AVAILABILITY FIGURE OR SALE GATE READS THE CORRECTION RECORD — the condition `INV-003`'s
     * first entry was built under, and it must survive a door being added.
     */
    public function test_no_availability_figure_or_sale_gate_reads_the_correction_record(): void
    {
        foreach ([
            'app/Support/Commerce/InventoryQuantities.php',
            'app/Support/Commerce/InventoryFigures.php',
            'app/Services/StockHolds.php',
        ] as $file) {
            $this->assertStringNotContainsString(
                'StockCorrections',
                $this->sourceWithoutComments(base_path($file)),
                $file . ' reads the correction record, which is an event log and not an authority'
            );
        }

        /* THE ENGINE MAY NOT READ IT EITHER. `ProductStockService` writes the columns; the record is
           the DOOR's to write, which is also why `adjustStock()` records nothing itself. */
        $this->assertStringNotContainsString(
            'StockCorrections',
            $this->sourceWithoutComments(base_path('app/Services/ProductStockService.php'))
        );
    }

    // ═════════════════════════════════════════════════════════════════ LANGUAGE

    /**
     * THE SCREEN AND ITS REFUSALS ARRIVE IN THE MERCHANT'S LANGUAGE, with the English premise first
     * so a case that passed because both locales render the same string cannot.
     */
    public function test_the_screen_and_a_refusal_are_served_in_arabic(): void
    {
        ['merchant' => $merchant, 'store' => $store] = $this->merchant();
        $product = $this->product($store->id, 9);

        $english = $this->body($this->actingAs($merchant)->get(route('stocktake.index')));
        $this->assertStringContainsString('Stocktake and adjustments', $english,
            'premise: the English heading is this string, so a difference below is a translation');

        /*
         * THE LOCALE IS SET THE WAY A REAL ARABIC MERCHANT SETS IT -- the `LANGUAGE` cookie.
         * `app()->setLocale('ar')` from a test body is UNDONE by the `setlocate` middleware during
         * the request, so the first draft of this case asserted Arabic against a page that had
         * rendered in English and failed for a reason that had nothing to do with the translation.
         */
        $arabic = $this->body(
            $this->actingAs($merchant)->withCookie('LANGUAGE', 'ar')->get(route('stocktake.index'))
        );
        $this->assertStringContainsString('الجرد والتعديلات', $arabic, 'the heading was not translated');
        $this->assertStringContainsString('عددتُ', $arabic, 'the count column was not translated');
        $this->assertStringNotContainsString('Stocktake and adjustments', $arabic);

        $this->actingAs($merchant)->withCookie('LANGUAGE', 'ar')->post(route('stocktake.count'), [
            'product_id' => $product, 'shown' => 9, 'counted' => -1,
        ]);

        $this->assertNotSame(
            StocktakeOutcomes::phrase(StocktakeOutcomes::NO_COUNT),
            session('error'),
            'the refusal was not translated'
        );
        $this->assertSame('أدخل عدد القطع التي عددتها.', session('error'));
    }

    /**
     * RIGHT-TO-LEFT: the screen is there, and the page really is in RTL.
     *
     * **THE DIRECTION IS A SETTING, NOT THE LOCALE**, and a case that set the locale and asserted
     * the content would pass against a page rendered `dir="ltr"` -- which is the half an Arabic
     * merchant actually sees go wrong. `layouts/app.blade.php` reads `SITE_RTL` out of the
     * `settings` table for the current store, so the row is inserted and the `dir="rtl"` assertion
     * is the premise that proves it took.
     */
    public function test_the_screen_renders_right_to_left(): void
    {
        ['merchant' => $merchant, 'store' => $store] = $this->merchant();
        $product = $this->product($store->id, 9);

        \App\Models\Setting::create([
            'name' => 'SITE_RTL',
            'value' => 'on',
            'store_id' => $store->id,
            'created_by' => $merchant->id,
        ]);
        (new \App\Models\Setting)->flushCache();
        Cache::flush();

        $body = $this->body(
            $this->actingAs($merchant)->withCookie('LANGUAGE', 'ar')->get(route('stocktake.index'))
        );

        $this->assertStringContainsString('dir="rtl"', $body,
            'premise: the page did not render right-to-left, so this case is not measuring RTL at all');
        $this->assertStringContainsString('الجرد والتعديلات', $body);
        $this->assertStringContainsString(
            (string) DB::table('products')->where('id', $product)->value('name'),
            $body,
            'the lines vanished in RTL'
        );
        $this->assertStringContainsString('name="counted"', $body, 'the count form vanished in RTL');
    }

    /** Every new string is in BOTH language files, which is what makes the case above possible. */
    public function test_every_new_string_is_in_both_language_files(): void
    {
        $en = json_decode((string) file_get_contents(base_path('resources/lang/en.json')), true);
        $ar = json_decode((string) file_get_contents(base_path('resources/lang/ar.json')), true);

        $strings = array_merge(
            array_map(
                static fn (string $o): string => StocktakeOutcomes::phrase($o),
                [
                    StocktakeOutcomes::COUNTED, StocktakeOutcomes::ADJUSTED, StocktakeOutcomes::UNCHANGED,
                    StocktakeOutcomes::FIGURE_MOVED, StocktakeOutcomes::NO_COUNT, StocktakeOutcomes::NO_DELTA,
                    StocktakeOutcomes::NOT_ENOUGH_TO_REMOVE, StocktakeOutcomes::NO_REASON,
                ]
            ),
            [
                'Stocktake and adjustments', 'Make the recorded figure match the shelf', 'I counted',
                'Adjust by', 'Record count', 'Choose a reason', 'Damaged', 'Lost or stolen',
                'Found more than recorded', 'Put back on the shelf', 'Another reason',
                'Done on the stocktake screen', 'You counted the shelf',
                'If the shelf and the record disagree, count the shelf or write off what is gone.',
            ]
        );

        foreach ($strings as $string) {
            $this->assertArrayHasKey($string, $en, 'en.json is missing: ' . $string);
            $this->assertArrayHasKey($string, $ar, 'ar.json is missing: ' . $string);
            $this->assertNotSame($string, $ar[$string], 'ar.json carries the English for: ' . $string);
        }
    }

    // ═════════════════════════════════════════════════════════════════ THE HISTORY READS IT BACK

    /**
     * THE HISTORY SCREEN SHOWS THE COUNT AND THE REASON — which is what makes the record worth
     * writing at all.
     *
     * The history view switched on the SOURCE only, so before this slice a stocktake row would have
     * rendered as *"A door that sets the figure"* with no reason at all, and the five adjustment
     * reasons — the whole answer to *"why is this 7 and not 9"* — would have been stored and never
     * displayed. A census over the record would have read clean.
     */
    public function test_the_history_screen_shows_the_count_and_the_reason(): void
    {
        ['merchant' => $merchant, 'store' => $store] = $this->merchant();
        $product = $this->product($store->id, 10);

        $this->actingAs($merchant)->post(route('stocktake.count'), [
            'product_id' => $product, 'shown' => 10, 'counted' => 8,
        ]);
        $this->actingAs($merchant)->post(route('stocktake.adjust'), [
            'product_id' => $product, 'delta' => -1,
            'reason' => StockCorrections::EVENT_ADJUSTMENT_DAMAGED,
        ]);

        $body = $this->body($this->actingAs($merchant)->get(route('inventory.history', $product)));

        $this->assertStringContainsString('Done on the stocktake screen', $body);
        $this->assertStringContainsString('You counted the shelf', $body);
        $this->assertStringContainsString('Damaged', $body);
        $this->assertStringNotContainsString('A door that sets the figure', $body,
            'the stocktake source fell through to the default label');
    }
}
