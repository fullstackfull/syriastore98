<?php

namespace Tests\Feature\Commerce;

use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\WarehouseInventory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\ScansPhpMethods;

/**
 * `INV-003` — MOVING UNITS BETWEEN WAREHOUSES, WITHOUT CHANGING HOW MANY THERE ARE.
 * =================================================================================================
 *
 * Plan text, verbatim from `docs/development/master-plan/MASTER-PRODUCT-PLAN-v1.0-WITH-AMENDMENTS.md`
 * §04-B:
 *
 *     INV-003  حركات المخزون والجرد والتحويلات والتعديلات.
 *              stock MOVEMENTS, STOCKTAKES, TRANSFERS and ADJUSTMENTS
 *
 * **THIS FILE IS THE TRANSFER AND DELIBERATELY NOT THE OTHER THREE, AND THE REASON IS A SCOPE RULE
 * RATHER THAN A BUDGET.** Movements already exist and are already measured — `App\Services\
 * StockMovement` records every decrement and restock, and `WarehouseStockSourcingTest` drives it. A
 * STOCKTAKE and an ADJUSTMENT both change the number of units the business believes it has, which
 * means writing `products.product_stock` — the single figure `ProductStockService`'s conditional
 * `UPDATE ... WHERE product_stock >= ?` compares against, and therefore the only oversell control
 * on this platform. CLAUDE.md §2 reserves a material change to stock business rules to the owner, so
 * a new surface that writes that column is not this lane's to build. A TRANSFER is different in
 * kind: **Σ is invariant**, so it needs no such authority.
 *
 * -------------------------------------------------------------------------------------------------
 * EVERY CASE ASSERTS THE AUTHORITATIVE TOTAL AS WELL AS THE TWO ALLOCATIONS
 * -------------------------------------------------------------------------------------------------
 *
 * A transfer test that only checked the two warehouses would pass against an implementation that
 * also moved `product_stock`, and that is the one defect in this feature that would reach money. So
 * the total is read — from the raw table, because `Product` is `Cachable` and CLAUDE.md records
 * three measured false readings where a builder write left an Eloquent read serving the pre-write
 * row — before and after every single move, refusals included.
 *
 * -------------------------------------------------------------------------------------------------
 * THE DEFAULT WAREHOUSE'S FIGURE IS DERIVED, WHICH IS WHY THERE ARE THREE SHAPES AND NOT ONE
 * -------------------------------------------------------------------------------------------------
 *
 * `WarehouseInventory` stores a row per EXPLICIT allocation and computes the default's figure as
 * `total − Σ(explicit)` ({@see WarehouseInventory::breakdownFor()}); `allocate()` refuses to store a
 * row for the default at all. So "move 5 from the default to the shop" writes ONE row and "move 5
 * from the shop to the default" DELETES from one — and the arithmetic that keeps Σ right is
 * different in each of the three directions. Driving only explicit→explicit would leave the two
 * cases where the derived side moves entirely unmeasured.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT THIS FILE CANNOT MEASURE, STATED RATHER THAN IMPLIED
 * -------------------------------------------------------------------------------------------------
 *
 * The suite is SQLite `:memory:`. Laravel's SQLite grammar compiles `lockForUpdate()` to NOTHING,
 * and SQLite serialises writers at the database level, so no case here can show a race — the same
 * blindness that hid the `updateOrInsert()` duplicate-key defect in `allocate()` until it was driven
 * on MariaDB. The concurrency claims in {@see WarehouseInventory::transfer()}'s docblock are proved
 * by `tests/Support/Security/bin/verify-warehouse-transfer-on-mysql.php` and NOT by this file. What
 * this file proves is the arithmetic, the refusals, the Σ invariant and the door.
 */
class WarehouseTransferTest extends SecurityTestCase
{
    use RefreshDatabase;
    use ScansPhpMethods;

    private const URI = '/warehouses/transfer/';

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.debug' => false]);
    }

    /** PREMISE: without the two tables every absence asserted below is vacuous. */
    public function test_the_premise_that_the_dimension_is_installed(): void
    {
        $this->assertTrue(
            WarehouseInventory::available(),
            'PREMISE: `warehouses` and `product_warehouse_stock` must exist under the suite.'
        );
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * The three shapes. Σ is invariant in all of them.
     * ---------------------------------------------------------------------------------------------
     */

    public function test_a_move_between_two_named_warehouses_leaves_the_total_alone(): void
    {
        [, $store] = $this->makeTenant();

        WarehouseInventory::createWarehouse($store->id, ['name' => 'Default depot']);
        $a = WarehouseInventory::createWarehouse($store->id, ['name' => 'Shop A']);
        $b = WarehouseInventory::createWarehouse($store->id, ['name' => 'Shop B']);

        $product = $this->product($store, 'Aleppo soap', 100);

        WarehouseInventory::allocate($store->id, $a, (int) $product->id, 0, 40);
        WarehouseInventory::allocate($store->id, $b, (int) $product->id, 0, 10);

        $this->assertSame(
            WarehouseInventory::ALLOCATED,
            WarehouseInventory::transfer($store->id, $a, $b, (int) $product->id, 0, 12)
        );

        /* 40 - 12 and 10 + 12. DELIBERATELY NOT EQUAL AFTERWARDS: with 40/10 and a move of 15 both
           sides land on 25, and an implementation that wrote the wrong figure to the wrong side
           would pass. */
        $this->assertSame(28, $this->held($a, $product->id), 'the source did not fall by 12');
        $this->assertSame(22, $this->held($b, $product->id), 'the destination did not rise by 12');
        $this->assertSame(
            100,
            $this->totalOf($product->id),
            'THE AUTHORITATIVE TOTAL MOVED. A transfer must be bookkeeping about where the units '
            . 'are, never a change to how many there are: `product_stock` is the only figure the '
            . 'oversell predicate names.'
        );

        /* AND THE DERIVED DEFAULT IS UNCHANGED TOO, which is the half an allocation-only assertion
           misses: Σ explicit stayed at 50, so the remainder stayed at 50. */
        $this->assertSame(50, $this->derivedDefault($store->id, (int) $product->id));
    }

    public function test_a_move_out_of_the_default_takes_it_from_the_derived_remainder(): void
    {
        [, $store] = $this->makeTenant();

        $default = WarehouseInventory::createWarehouse($store->id, ['name' => 'Default depot']);
        $shop = WarehouseInventory::createWarehouse($store->id, ['name' => 'Shop A']);

        $product = $this->product($store, 'Laurel soap', 60);

        $this->assertSame(
            60,
            $this->derivedDefault($store->id, (int) $product->id),
            'premise: with no explicit allocation the default holds everything'
        );

        $this->assertSame(
            WarehouseInventory::ALLOCATED,
            WarehouseInventory::transfer($store->id, $default, $shop, (int) $product->id, 0, 25)
        );

        $this->assertSame(25, $this->held($shop, $product->id), 'the destination row was not created');
        $this->assertSame(
            35,
            $this->derivedDefault($store->id, (int) $product->id),
            'the derived remainder did not fall by what left it'
        );
        $this->assertSame(60, $this->totalOf($product->id), 'the total moved');

        /* NO ROW WAS WRITTEN FOR THE DEFAULT. One would sit inside the sum that derives its own
           figure, which is why `allocate()` refuses to create one at all. */
        $this->assertNull(
            DB::table('product_warehouse_stock')
                ->where('warehouse_id', $default)
                ->where('product_id', $product->id)
                ->value('quantity'),
            'a stored row for the default would be inside the sum that derives the default'
        );
    }

    public function test_a_move_into_the_default_gives_the_units_back_to_the_remainder(): void
    {
        [, $store] = $this->makeTenant();

        $default = WarehouseInventory::createWarehouse($store->id, ['name' => 'Default depot']);
        $shop = WarehouseInventory::createWarehouse($store->id, ['name' => 'Shop A']);

        $product = $this->product($store, 'Pistachio', 80);

        WarehouseInventory::allocate($store->id, $shop, (int) $product->id, 0, 30);

        $this->assertSame(
            WarehouseInventory::ALLOCATED,
            WarehouseInventory::transfer($store->id, $shop, $default, (int) $product->id, 0, 30)
        );

        $this->assertSame(
            80,
            $this->derivedDefault($store->id, (int) $product->id),
            'the remainder did not take the units back'
        );
        $this->assertSame(80, $this->totalOf($product->id), 'the total moved');

        /* THE EMPTIED ROW IS GONE, not stored as a zero: the breakdown must not print a warehouse
           holding nothing, which is the same tidy-up `sourceFrom()` performs. */
        $this->assertNull(
            DB::table('product_warehouse_stock')
                ->where('warehouse_id', $shop)
                ->where('product_id', $product->id)
                ->value('quantity'),
            'an emptied allocation row was left behind as a zero'
        );
    }

    /**
     * A MOVE ONTO A WAREHOUSE THAT ALREADY HOLDS UNITS **ADDS**.
     *
     * The one place this method's vocabulary differs from `allocate()`'s, and getting it wrong is
     * silent: `allocate()` SETS, because a merchant types into a box that already shows a figure, so
     * accumulating there would land the sum of what they saw and what they typed. A TRANSFER moves a
     * lorry-load onto whatever is on the shelf. Replacing would destroy the units already there
     * while the total stayed the same — i.e. it would leak them into the derived default.
     */
    public function test_a_move_adds_to_the_destination_rather_than_replacing_it(): void
    {
        [, $store] = $this->makeTenant();

        WarehouseInventory::createWarehouse($store->id, ['name' => 'Default depot']);
        $a = WarehouseInventory::createWarehouse($store->id, ['name' => 'Shop A']);
        $b = WarehouseInventory::createWarehouse($store->id, ['name' => 'Shop B']);

        $product = $this->product($store, 'Olive oil', 100);

        WarehouseInventory::allocate($store->id, $a, (int) $product->id, 0, 20);
        WarehouseInventory::allocate($store->id, $b, (int) $product->id, 0, 7);

        WarehouseInventory::transfer($store->id, $a, $b, (int) $product->id, 0, 5);

        $this->assertSame(
            12,
            $this->held($b, $product->id),
            'the destination was REPLACED with 5 instead of raised to 12 -- the 7 units already '
            . 'there would have leaked into the derived default'
        );
        $this->assertSame(15, $this->held($a, $product->id));
        $this->assertSame(100, $this->totalOf($product->id));
        $this->assertSame(73, $this->derivedDefault($store->id, (int) $product->id));
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * The refusals. Each has its own constant and its own sentence.
     * ---------------------------------------------------------------------------------------------
     */

    /**
     * IT REFUSES RATHER THAN CLAMPING, WHICH IS THE OPPOSITE OF {@see WarehouseInventory::sourceFrom()}.
     *
     * That method clamps because it serves a sale already in flight. A transfer is a merchant's
     * instruction about where their goods ARE, and moving 7 of a requested 10 would quietly make a
     * different instruction — the merchant believes the lorry carried 10.
     */
    public function test_a_source_that_does_not_hold_enough_is_refused_and_nothing_moves(): void
    {
        [, $store] = $this->makeTenant();

        WarehouseInventory::createWarehouse($store->id, ['name' => 'Default depot']);
        $a = WarehouseInventory::createWarehouse($store->id, ['name' => 'Shop A']);
        $b = WarehouseInventory::createWarehouse($store->id, ['name' => 'Shop B']);

        $product = $this->product($store, 'Soap', 100);

        WarehouseInventory::allocate($store->id, $a, (int) $product->id, 0, 7);

        $this->assertSame(
            WarehouseInventory::REFUSED_BEYOND_HELD,
            WarehouseInventory::transfer($store->id, $a, $b, (int) $product->id, 0, 10)
        );

        $this->assertSame(7, $this->held($a, $product->id), 'the source was partially emptied');
        $this->assertNull(
            DB::table('product_warehouse_stock')
                ->where('warehouse_id', $b)
                ->where('product_id', $product->id)
                ->value('quantity'),
            'the destination received a partial move'
        );
        $this->assertSame(100, $this->totalOf($product->id));
    }

    /**
     * THE DEFAULT-AS-SOURCE CONSTRAINT IS A SUM, AND THIS IS THE CASE THAT PROVES IT IS CHECKED.
     *
     * The default "holds" `total − Σ explicit`, so moving out of it may not push the explicit side
     * past the total. There is no single row whose `WHERE` can express that, which is why the
     * implementation reads the sum under a lock rather than using a conditional decrement.
     */
    public function test_a_move_out_of_the_default_cannot_exceed_what_the_remainder_holds(): void
    {
        [, $store] = $this->makeTenant();

        $default = WarehouseInventory::createWarehouse($store->id, ['name' => 'Default depot']);
        $shop = WarehouseInventory::createWarehouse($store->id, ['name' => 'Shop A']);

        $product = $this->product($store, 'Figs', 30);

        WarehouseInventory::allocate($store->id, $shop, (int) $product->id, 0, 25);

        $this->assertSame(
            5,
            $this->derivedDefault($store->id, (int) $product->id),
            'premise: the remainder is 30 - 25'
        );

        $this->assertSame(
            WarehouseInventory::REFUSED_BEYOND_HELD,
            WarehouseInventory::transfer($store->id, $default, $shop, (int) $product->id, 0, 6),
            'the sum constraint was not checked, so the explicit side could exceed the total and '
            . 'the derived default would read NEGATIVE -- units invented out of arithmetic'
        );

        $this->assertSame(25, $this->held($shop, $product->id));
        $this->assertSame(5, $this->derivedDefault($store->id, (int) $product->id));

        /* AND THE BOUNDARY IS ADMITTED, so the refusal is not simply "always no". */
        $this->assertSame(
            WarehouseInventory::ALLOCATED,
            WarehouseInventory::transfer($store->id, $default, $shop, (int) $product->id, 0, 5)
        );
        $this->assertSame(30, $this->held($shop, $product->id));
        $this->assertSame(0, $this->derivedDefault($store->id, (int) $product->id));
        $this->assertSame(30, $this->totalOf($product->id));
    }

    public function test_the_same_warehouse_on_both_sides_is_refused_by_its_own_name(): void
    {
        [, $store] = $this->makeTenant();

        WarehouseInventory::createWarehouse($store->id, ['name' => 'Default depot']);
        $a = WarehouseInventory::createWarehouse($store->id, ['name' => 'Shop A']);

        $product = $this->product($store, 'Soap', 50);
        WarehouseInventory::allocate($store->id, $a, (int) $product->id, 0, 20);

        $this->assertSame(
            WarehouseInventory::REFUSED_SAME_WAREHOUSE,
            WarehouseInventory::transfer($store->id, $a, $a, (int) $product->id, 0, 5),
            'a self-move must not be reported as ALLOCATED: it would be a write that claims to '
            . 'have moved units and did not'
        );

        $this->assertSame(20, $this->held($a, $product->id));
    }

    public function test_zero_and_a_negative_are_refused_rather_than_treated_as_a_delete(): void
    {
        [, $store] = $this->makeTenant();

        WarehouseInventory::createWarehouse($store->id, ['name' => 'Default depot']);
        $a = WarehouseInventory::createWarehouse($store->id, ['name' => 'Shop A']);
        $b = WarehouseInventory::createWarehouse($store->id, ['name' => 'Shop B']);

        $product = $this->product($store, 'Soap', 50);
        WarehouseInventory::allocate($store->id, $a, (int) $product->id, 0, 20);

        /* `allocate(0)` DELETES the row, which is a meaningful instruction there. A move of nothing
           is not, and reporting it as ALLOCATED would tell a merchant their goods had been moved. */
        $this->assertSame(
            WarehouseInventory::REFUSED_NEGATIVE,
            WarehouseInventory::transfer($store->id, $a, $b, (int) $product->id, 0, 0)
        );
        $this->assertSame(
            WarehouseInventory::REFUSED_NEGATIVE,
            WarehouseInventory::transfer($store->id, $a, $b, (int) $product->id, 0, -5)
        );

        $this->assertSame(20, $this->held($a, $product->id), 'a zero or negative move changed a row');
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * Tenancy. `Product` is NOT in `scoped_models`, so each predicate is the whole control.
     * ---------------------------------------------------------------------------------------------
     */

    /**
     * A STORE CANNOT MOVE UNITS INTO OR OUT OF ANOTHER STORE'S WAREHOUSE.
     *
     * Both ends are driven, because a one-sided check is the shape that ships: the SOURCE being
     * checked and the DESTINATION not would let a merchant push their own units into another
     * tenant's depot, and the reverse would let them pull another tenant's units into their own.
     */
    public function test_neither_end_of_a_move_may_be_another_tenants_warehouse(): void
    {
        [, $mine] = $this->makeTenant();
        [, $theirs] = $this->makeTenant();

        WarehouseInventory::createWarehouse($mine->id, ['name' => 'My default']);
        $myShop = WarehouseInventory::createWarehouse($mine->id, ['name' => 'My shop']);
        $theirShop = WarehouseInventory::createWarehouse($theirs->id, ['name' => 'Their shop']);

        $product = $this->product($mine, 'Soap', 50);
        WarehouseInventory::allocate($mine->id, $myShop, (int) $product->id, 0, 20);

        $this->assertSame(
            WarehouseInventory::REFUSED_FOREIGN_WAREHOUSE,
            WarehouseInventory::transfer($mine->id, $myShop, $theirShop, (int) $product->id, 0, 5),
            'units could be pushed into another tenant\'s depot'
        );

        $this->assertSame(
            WarehouseInventory::REFUSED_FOREIGN_WAREHOUSE,
            WarehouseInventory::transfer($mine->id, $theirShop, $myShop, (int) $product->id, 0, 5),
            'units could be pulled out of another tenant\'s depot'
        );

        $this->assertSame(20, $this->held($myShop, $product->id));
        $this->assertSame(0, (int) DB::table('product_warehouse_stock')
            ->where('warehouse_id', $theirShop)->count());
    }

    /**
     * ANOTHER STORE'S PRODUCT CANNOT BE MOVED BETWEEN THIS STORE'S OWN WAREHOUSES.
     *
     * This is the S19 stock-drain shape: `Product::find($id)` reaches every tenant's catalogue,
     * because `Product` carries a `StoreScope` that SHORT-CIRCUITS for a model absent from
     * `config/tenancy.php`'s `scoped_models` — so `getGlobalScopes()` answers `[StoreScope]` while
     * no predicate is ever added, for any principal. Both warehouses here are genuinely this
     * store's, so the only thing that can refuse is `totalFor()`'s own `where('store_id', ...)`,
     * which is why the total is read INSIDE the service rather than taken as an argument.
     */
    public function test_a_foreign_product_is_refused_even_between_two_of_my_own_warehouses(): void
    {
        [, $mine] = $this->makeTenant();
        [, $theirs] = $this->makeTenant();

        $default = WarehouseInventory::createWarehouse($mine->id, ['name' => 'My default']);
        $myShop = WarehouseInventory::createWarehouse($mine->id, ['name' => 'My shop']);

        $theirProduct = $this->product($theirs, 'Their product', 90);

        $this->assertSame(
            WarehouseInventory::REFUSED_FOREIGN_PRODUCT,
            WarehouseInventory::transfer($mine->id, $default, $myShop, (int) $theirProduct->id, 0, 5)
        );

        $this->assertSame(
            90,
            $this->totalOf($theirProduct->id),
            'another tenant\'s total was touched'
        );
        $this->assertSame(0, (int) DB::table('product_warehouse_stock')
            ->where('product_id', $theirProduct->id)->count());
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * The variant dimension, which is a different column and a different invariant.
     * ---------------------------------------------------------------------------------------------
     */

    public function test_a_variant_move_touches_the_variants_own_rows_and_not_the_products(): void
    {
        [, $store] = $this->makeTenant();

        WarehouseInventory::createWarehouse($store->id, ['name' => 'Default depot']);
        $a = WarehouseInventory::createWarehouse($store->id, ['name' => 'Shop A']);
        $b = WarehouseInventory::createWarehouse($store->id, ['name' => 'Shop B']);

        $product = $this->product($store, 'Tee', 0);
        $product->variant_product = 1;
        $product->save();

        $variant = $this->variant($store, (int) $product->id, 40);

        WarehouseInventory::allocate($store->id, $a, (int) $product->id, (int) $variant->id, 30);

        $this->assertSame(
            WarehouseInventory::ALLOCATED,
            WarehouseInventory::transfer(
                $store->id,
                $a,
                $b,
                (int) $product->id,
                (int) $variant->id,
                12
            )
        );

        $this->assertSame(18, $this->heldVariant($a, $product->id, $variant->id));
        $this->assertSame(12, $this->heldVariant($b, $product->id, $variant->id));

        $this->assertSame(
            40,
            (int) DB::table('product_variants')->where('id', $variant->id)->value('stock'),
            'the variant\'s authoritative stock moved'
        );

        /* AND NOT ONE ROW IN THE PRODUCT'S OWN DIMENSION (`variant_id = 0`). A variant line sells
           from `product_variants.stock` and is sourced from a `variant_id`-keyed row, so a move
           that landed on the product's dimension would be invisible to every sale. */
        $this->assertSame(
            0,
            (int) DB::table('product_warehouse_stock')
                ->where('product_id', $product->id)
                ->where('variant_id', 0)
                ->count(),
            'the move landed on the product\'s dimension instead of the variant\'s'
        );
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * The merchant's door
     * ---------------------------------------------------------------------------------------------
     */

    public function test_a_merchant_moves_units_through_the_screen(): void
    {
        [$merchant, $store] = $this->makeTenant();

        WarehouseInventory::createWarehouse($store->id, ['name' => 'Default depot']);
        $a = WarehouseInventory::createWarehouse($store->id, ['name' => 'Shop A']);
        $b = WarehouseInventory::createWarehouse($store->id, ['name' => 'Shop B']);

        $product = $this->product($store, 'Soap', 100);
        WarehouseInventory::allocate($store->id, $a, (int) $product->id, 0, 40);

        $response = $this->actingAs($this->merchantOn($store, $merchant))->post(
            self::URI . $product->id,
            ['from_warehouse_id' => $a, 'to_warehouse_id' => $b, 'quantity' => 15]
        );

        $this->assertTrue($response->isRedirect());
        $this->assertSame(__('Moved those units.'), session('success'));

        $this->assertSame(25, $this->held($a, $product->id));
        $this->assertSame(15, $this->held($b, $product->id));
        $this->assertSame(100, $this->totalOf($product->id), 'the door moved the authoritative total');
    }

    /**
     * THE DOOR'S VARIANT PLUMBING, DRIVEN OVER HTTP.
     *
     * ADDED BECAUSE A MUTATION SURVIVED. Replacing the handler's `$variantId` with
     * `WarehouseInventory::NO_VARIANT` — i.e. ignoring the posted dimension entirely and moving the
     * PRODUCT's units instead — passed every case in this file: the service-level variant case
     * calls the service directly, and no HTTP case posted a `variant_id`. A move that lands on the
     * product's dimension is invisible to every variant sale, because a variant line is sourced
     * from a `variant_id`-keyed row.
     */
    public function test_a_merchant_moves_a_variants_units_through_the_screen(): void
    {
        [$merchant, $store] = $this->makeTenant();

        WarehouseInventory::createWarehouse($store->id, ['name' => 'Default depot']);
        $a = WarehouseInventory::createWarehouse($store->id, ['name' => 'Shop A']);
        $b = WarehouseInventory::createWarehouse($store->id, ['name' => 'Shop B']);

        $product = $this->product($store, 'Tee', 0);
        $product->variant_product = 1;
        $product->save();

        $variant = $this->variant($store, (int) $product->id, 40);

        WarehouseInventory::allocate($store->id, $a, (int) $product->id, (int) $variant->id, 30);

        $response = $this->actingAs($this->merchantOn($store, $merchant))->post(
            self::URI . $product->id,
            [
                'from_warehouse_id' => $a,
                'to_warehouse_id' => $b,
                'quantity' => 12,
                'variant_id' => $variant->id,
            ]
        );

        $this->assertTrue($response->isRedirect());
        $this->assertSame(__('Moved those units.'), session('success'));

        $this->assertSame(18, $this->heldVariant($a, $product->id, $variant->id));
        $this->assertSame(12, $this->heldVariant($b, $product->id, $variant->id));

        /* AND NOTHING LANDED ON THE PRODUCT'S OWN DIMENSION. The product's `product_stock` is 0
           here, so a move that ignored the posted variant would have been refused as
           `REFUSED_BEYOND_HELD` and read as a plain refusal — which is why this asserts the ROWS
           and not only the flash. */
        $this->assertSame(
            0,
            (int) DB::table('product_warehouse_stock')
                ->where('product_id', $product->id)
                ->where('variant_id', 0)
                ->count(),
            'the door dropped the posted variant and moved the product\'s dimension instead'
        );
    }

    /**
     * A POSTED `product` CANNOT REDIRECT THE WRITE.
     *
     * CLAUDE.md: `Request::__get` reads `all()` BEFORE route parameters, so a posted key of the same
     * name beats the URL segment — measured on `order-status-change` as `P1-ORD-04`. This handler
     * takes the route's own parameter, and the hostile body proves it: a `product` and a `store_id`
     * are both posted and both must be ignored.
     */
    public function test_a_posted_product_and_store_id_are_ignored(): void
    {
        [$merchant, $mine] = $this->makeTenant();
        [, $theirs] = $this->makeTenant();

        WarehouseInventory::createWarehouse($mine->id, ['name' => 'My default']);
        $a = WarehouseInventory::createWarehouse($mine->id, ['name' => 'Shop A']);
        $b = WarehouseInventory::createWarehouse($mine->id, ['name' => 'Shop B']);

        $mineProduct = $this->product($mine, 'Mine', 100);
        $theirProduct = $this->product($theirs, 'Theirs', 100);

        WarehouseInventory::allocate($mine->id, $a, (int) $mineProduct->id, 0, 40);

        $this->actingAs($this->merchantOn($mine, $merchant))->post(
            self::URI . $mineProduct->id,
            [
                'from_warehouse_id' => $a,
                'to_warehouse_id' => $b,
                'quantity' => 10,
                'product' => $theirProduct->id,
                'store_id' => $theirs->id,
            ]
        );

        $this->assertSame(30, $this->held($a, $mineProduct->id), 'the URL\'s product was not the one moved');
        $this->assertSame(10, $this->held($b, $mineProduct->id));
        $this->assertSame(
            0,
            (int) DB::table('product_warehouse_stock')->where('product_id', $theirProduct->id)->count(),
            'the posted product id reached another tenant\'s catalogue'
        );
    }

    /**
     * THE HANDLER'S OWN REFUSAL, CALLED DIRECTLY.
     *
     * CLAUDE.md §1: a handler-level check behind an `abort()`ing middleware is INVISIBLE to an HTTP
     * test — the middleware answers and the handler never runs, so the route refuses whether or not
     * the handler checks anything (`GAP-307` admitted a `Customer` typed `super admin` behind a gate
     * whose HTTP tests were green). These routes carry no permission middleware today, which is
     * exactly the state in which somebody adds some and the HTTP cases stop measuring the handler.
     */
    public function test_the_handler_refuses_a_foreign_warehouse_when_called_directly(): void
    {
        [$merchant, $mine] = $this->makeTenant();
        [, $theirs] = $this->makeTenant();

        WarehouseInventory::createWarehouse($mine->id, ['name' => 'My default']);
        $myShop = WarehouseInventory::createWarehouse($mine->id, ['name' => 'My shop']);
        $theirShop = WarehouseInventory::createWarehouse($theirs->id, ['name' => 'Their shop']);

        $product = $this->product($mine, 'Soap', 50);

        $this->actingAs($this->merchantOn($mine, $merchant));

        $request = \Illuminate\Http\Request::create(
            self::URI . $product->id,
            'POST',
            ['from_warehouse_id' => $myShop, 'to_warehouse_id' => $theirShop, 'quantity' => 5]
        );

        $response = (new \App\Http\Controllers\WarehouseController())
            ->transfer($request, (string) $product->id);

        $this->assertTrue($response->isRedirect());
        $this->assertSame(
            __('Warehouse not found.'),
            session('error'),
            'the handler must refuse by the REASON: CLAUDE.md records that a refusal asserted '
            . 'without its reason is satisfied by any refusal, a crash included'
        );
    }

    public function test_the_refusals_each_reach_the_merchant_as_their_own_sentence(): void
    {
        [$merchant, $store] = $this->makeTenant();

        WarehouseInventory::createWarehouse($store->id, ['name' => 'Default depot']);
        $a = WarehouseInventory::createWarehouse($store->id, ['name' => 'Shop A']);
        $b = WarehouseInventory::createWarehouse($store->id, ['name' => 'Shop B']);

        $product = $this->product($store, 'Soap', 100);
        WarehouseInventory::allocate($store->id, $a, (int) $product->id, 0, 3);

        $actor = $this->merchantOn($store, $merchant);

        $cases = [
            'Those are the same warehouse, so there is nothing to move.'
                => ['from_warehouse_id' => $a, 'to_warehouse_id' => $a, 'quantity' => 1],
            'Enter how many units to move, as a whole number above zero.'
                => ['from_warehouse_id' => $a, 'to_warehouse_id' => $b, 'quantity' => 0],
            'That warehouse does not hold that many of this product right now.'
                => ['from_warehouse_id' => $a, 'to_warehouse_id' => $b, 'quantity' => 9],
            'That is not a figure this screen can move.'
                => ['from_warehouse_id' => 'nope', 'to_warehouse_id' => $b, 'quantity' => 1],
            'That is not a variant this screen can move.'
                => ['from_warehouse_id' => $a, 'to_warehouse_id' => $b, 'quantity' => 1, 'variant_id' => -1],
        ];

        foreach ($cases as $expected => $body) {
            session()->forget('error');

            $this->actingAs($actor)->post(self::URI . $product->id, $body);

            $this->assertSame(
                __($expected),
                session('error'),
                'the refusal for ' . json_encode($body) . ' did not name its own reason'
            );
        }

        $this->assertSame(3, $this->held($a, $product->id), 'a refused move changed a figure');
        $this->assertSame(100, $this->totalOf($product->id));
    }

    public function test_a_signed_out_visitor_cannot_move_anything(): void
    {
        [, $store] = $this->makeTenant();

        WarehouseInventory::createWarehouse($store->id, ['name' => 'Default depot']);
        $a = WarehouseInventory::createWarehouse($store->id, ['name' => 'Shop A']);
        $b = WarehouseInventory::createWarehouse($store->id, ['name' => 'Shop B']);

        $product = $this->product($store, 'Soap', 100);
        WarehouseInventory::allocate($store->id, $a, (int) $product->id, 0, 40);

        $response = $this->post(self::URI . $product->id, [
            'from_warehouse_id' => $a,
            'to_warehouse_id' => $b,
            'quantity' => 10,
        ]);

        $this->assertTrue($response->isRedirect(), 'the route is not behind the group\'s auth');
        $this->assertSame(40, $this->held($a, $product->id), 'a signed-out visitor moved units');
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * The screen
     * ---------------------------------------------------------------------------------------------
     */

    /**
     * THE FORM OFFERS THE DEFAULT ON BOTH SIDES, which is the one way it differs from the allocation
     * box beside it — and the difference is load-bearing, not cosmetic. `allocate()` refuses a
     * figure for the default, so that box offers the list with the default removed; a MOVE needs no
     * row for the default at all. Leaving it out would make the commonest real move — "some of this
     * is now on the shelf at the second shop" — unexpressible.
     */
    public function test_the_stock_screen_offers_a_move_with_the_default_on_both_sides(): void
    {
        [$merchant, $store] = $this->makeTenant();

        $default = WarehouseInventory::createWarehouse($store->id, ['name' => 'Default depot']);
        $shop = WarehouseInventory::createWarehouse($store->id, ['name' => 'Shop A']);

        $product = $this->product($store, 'Soap', 100);

        $response = $this->actingAs($this->merchantOn($store, $merchant))->get('/warehouses/stock');

        $response->assertOk();
        $html = (string) $response->getContent();

        $this->assertStringContainsString(
            'data-ss-warehouse-transfer="' . $product->id . '"',
            $html,
            'the move form is not on the screen'
        );

        /* BOTH SELECTS, EACH CARRYING BOTH WAREHOUSES. Keyed on the id attribute so the assertion
           cannot be satisfied by the allocation box's own select, which offers a different list. */
        foreach (['from', 'to'] as $side) {
            $marker = 'id="transfer-' . $side . '-' . $product->id . '"';
            $at = strpos($html, $marker);

            $this->assertNotFalse($at, 'the ' . $side . ' select is missing');

            $select = substr($html, $at, (int) (strpos($html, '</select>', $at) - $at));

            $this->assertStringContainsString(
                'value="' . $default . '"',
                $select,
                'the DEFAULT warehouse is not offered as a ' . $side . ', so the commonest real '
                . 'move cannot be expressed'
            );
            $this->assertStringContainsString('value="' . $shop . '"', $select);
        }
    }

    public function test_a_store_with_one_warehouse_is_offered_no_move_at_all(): void
    {
        [$merchant, $store] = $this->makeTenant();

        WarehouseInventory::createWarehouse($store->id, ['name' => 'Only depot']);
        $product = $this->product($store, 'Soap', 100);

        $response = $this->actingAs($this->merchantOn($store, $merchant))->get('/warehouses/stock');

        $response->assertOk();
        $this->assertStringNotContainsString(
            'data-ss-warehouse-transfer',
            (string) $response->getContent(),
            'a move form with one warehouse can only ever be refused, so offering it is a trap'
        );
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * The census that keeps the whole feature honest
     * ---------------------------------------------------------------------------------------------
     */

    /**
     * NEITHER `transfer()` NOR ITS DOOR WRITES THE AUTHORITATIVE TOTAL.
     *
     * Every case above asserts the stored total afterwards, which measures the behaviour of the code
     * as written. This asks the structural question instead, because a stocktake or an adjustment
     * added later would be the natural place to reuse this method — and the first thing either needs
     * is to write `product_stock`. The census says so at review time rather than after a sale.
     *
     * THE SAFE SET IS ENUMERATED RATHER THAN A LIST OF DANGEROUS SPELLINGS, per CLAUDE.md §3: a read
     * is allowed (`value(`, `lockForUpdate(`), and ANY other statement naming the two authoritative
     * tables is a finding by default. A list of forbidden verbs would be short by whichever one
     * nobody thought of.
     */
    public function test_no_part_of_this_feature_writes_the_authoritative_stock_columns(): void
    {
        $files = [
            'WarehouseInventory' => 'app/Services/WarehouseInventory.php',
            'WarehouseController' => 'app/Http/Controllers/WarehouseController.php',
        ];

        $bodies = [];

        foreach ($files as $label => $relative) {
            foreach ($this->methodsIn($relative) as $method) {
                if ($method['name'] === 'transfer') {
                    $bodies[$label . '::transfer'] = $method['body'];
                }
            }
        }

        $this->assertCount(
            2,
            $bodies,
            'the census must find exactly one `transfer` in each file; a census that finds nothing '
            . 'is the one kind of test that reports success for having measured nothing'
        );

        foreach ($bodies as $name => $body) {

            foreach (["'products'", "'product_variants'"] as $table) {
                $offset = 0;

                while (($at = strpos($body, $table, $offset)) !== false) {
                    $offset = $at + 1;

                    /*
                     * THE WINDOW IS ONE BUILDER CHAIN, NOT THE STATEMENT, AND THE DIFFERENCE IS A
                     * MEASURED SURVIVOR. The first form of this census took the whole statement —
                     * previous `;` to next `;` — which CLAUDE.md's rule about scoping a search to
                     * the block would seem to satisfy. It does not here: the locked read is a
                     * TERNARY whose two arms name `product_variants` and `products` in ONE
                     * statement, so removing the lock from one arm left the other arm's
                     * `lockForUpdate()` inside the window and the mutation SURVIVED. The window now
                     * ends at the next `;` **or the next `DB::table(`, whichever comes first**, so
                     * each chain is judged on its own.
                     */
                    $end = strpos($body, ';', $at);
                    $nextChain = strpos($body, 'DB::table(', $at + strlen($table));
                    $stop = min(
                        $end === false ? strlen($body) : $end,
                        $nextChain === false ? strlen($body) : $nextChain
                    );
                    $chain = substr($body, $at, $stop - $at);

                    $this->assertStringContainsString(
                        'lockForUpdate()',
                        $chain,
                        $name . ' names ' . $table . ' in a chain that is not the LOCKED read of '
                        . 'the authoritative total. Writing that column from here would make a '
                        . 'transfer a change to how many units exist, which is the owner\'s '
                        . 'decision and not this feature\'s; reading it without the lock would let '
                        . 'a concurrent writer move it between the check and the write: '
                        . trim($chain)
                    );
                }
            }
        }
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * Fixtures
     * ---------------------------------------------------------------------------------------------
     */

    private function merchantOn($store, $merchant)
    {
        $merchant->current_store = $store->id;
        $merchant->save();

        return $merchant->fresh();
    }

    /** Written through Eloquent: `Product` is `Cachable` and a raw insert leaves reads stale. */
    private function product($store, string $name, int $stock): Product
    {
        $product = new Product();
        $product->name = $name;
        $product->slug = \Illuminate\Support\Str::slug($name) . '-' . $store->id . '-' . uniqid();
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
        $product->save();

        return $product->fresh();
    }

    private function variant($store, int $productId, int $stock): ProductVariant
    {
        $variant = new ProductVariant();
        $variant->product_id = $productId;
        $variant->variant = 'S-Red';
        $variant->sku = 'TR-' . $productId . '-' . uniqid();
        $variant->price = 10;
        $variant->stock = $stock;
        $variant->stock_order_status = 'not_allow';
        $variant->variation_option = 'manage_stock';
        $variant->store_id = $store->id;
        $variant->save();

        return $variant->fresh();
    }

    /** RAW, so no global scope and no model cache can answer for the table. */
    private function held($warehouseId, $productId): int
    {
        return (int) DB::table('product_warehouse_stock')
            ->where('warehouse_id', $warehouseId)
            ->where('product_id', $productId)
            ->where('variant_id', 0)
            ->value('quantity');
    }

    private function heldVariant($warehouseId, $productId, $variantId): int
    {
        return (int) DB::table('product_warehouse_stock')
            ->where('warehouse_id', $warehouseId)
            ->where('product_id', $productId)
            ->where('variant_id', $variantId)
            ->value('quantity');
    }

    private function totalOf($productId): int
    {
        return (int) DB::table('products')->where('id', $productId)->value('product_stock');
    }

    /** The default's figure as the breakdown derives it: `total − Σ(explicit)`. */
    private function derivedDefault(int $storeId, int $productId, int $variantId = 0): int
    {
        foreach (WarehouseInventory::breakdownFor($storeId, $productId, $variantId) as $line) {
            if (! empty($line['is_default'])) {
                return (int) $line['quantity'];
            }
        }

        $this->fail('the breakdown has no default line, so the derived figure cannot be read');
    }
}
