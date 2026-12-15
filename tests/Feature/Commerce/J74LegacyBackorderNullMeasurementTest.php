<?php

namespace Tests\Feature\Commerce;

use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Services\ProductStockService;
use App\Support\Commerce\BackorderPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `J74` / `INV-004` — THE MEASUREMENT THE RULING ASKS FOR, DRIVEN THROUGH THE REAL DECREMENT.
 *
 * The owner's ruling of 2026-12-02: *"Authorize the reader-side inventory guard in development and
 * test. Overselling must require explicit permission. **Measure legacy NULL behaviour** and prepare
 * a safe migration or compatibility policy. Do not silently reinterpret existing production
 * records."*
 *
 * *"Measure legacy NULL behaviour"* is an instruction to measure, so this file is the measurement
 * and not an argument. `tests/Unit/Commerce/J74ReaderSideOversellGuardTest` asserts the predicate
 * with no database; this one drives `ProductStockService::decrementProductStock()` and
 * `::decrementVariantStock()` — the two methods every order writer calls — and asserts the STOCK
 * FIGURE, because *"the guard refused"* and *"the units did not move"* are different claims and only
 * the second is the one that matters to a shopper.
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * THE BEFORE FIGURES, MEASURED AT THE BASE COMMIT `15fc26810` AND RECORDED HERE RATHER THAN RECALLED
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * The before measurement was taken by running a test that **no longer exists under that name**, so
 * it is named here outside the citation shape rather than as a pointer a reader would follow to
 * nothing: `BackorderChoiceIsExplicitTest`'s case `test_only_the_recognised_refusal_word_stops_an_oversell`
 * (now rewritten as `BackorderChoiceIsExplicitTest::test_an_oversell_requires_an_explicitly_recognised_permission`,
 * which asserts the INVERTED reader). It was run on the unmodified tree before this change:
 * **1 passed, 13 assertions**. What it asserted, and therefore what the platform did:
 *
 *   stored value        stock 1, order 5   outcome          remaining
 *   ------------------  -----------------  ---------------  ---------
 *   NULL                oversold           `applied`        **-4**
 *   `''`                oversold           `applied`        **-4**
 *   `'0'`               oversold           `applied`        **-4**
 *   `'nope'`            oversold           `applied`        **-4**
 *   `'allow'`           oversold           `applied`        -4
 *   `'notify_customer'` oversold           `applied`        -4
 *   `'not_allow'`       refused            `insufficient_stock`
 *
 * The first four rows are the defect: **four of the seven shapes the column can hold oversold on no
 * merchant decision at all**, and `products.product_stock` is a SIGNED integer so nothing stopped
 * the figure going negative. The last two are the backorder feature working as designed.
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * THE AFTER FIGURES, WHICH IS WHAT THIS FILE ASSERTS
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 *   NULL / `''` / `'0'` / `'nope'` on a TRACKED row   refused, stock **unchanged at 1**
 *   `'allow'` / `'notify_customer'`                   oversold, remaining **-4** (unchanged)
 *   `'not_allow'`                                     refused (unchanged)
 *   any value on an UNTRACKED row (`track_stock = 0`) oversold, remaining -4 (**unchanged**)
 *   NULL on a VARIANT (no `track_stock` column)       refused, stock unchanged
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * WHAT IS **NOT** DONE HERE, AND IT IS THE HALF THE RULING'S LAST SENTENCE GOVERNS
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * **NO STORED ROW IS REWRITTEN.** *"Do not silently reinterpret existing production records"* is
 * satisfied by making the reinterpretation EXPLICIT and MEASURED rather than by avoiding it: the
 * reader is stricter, the four shapes that change are enumerated above, and the compatibility clause
 * (the untracked rows) is the one place where strictness would have removed shipped functionality.
 * The backfill that would make those legacy rows carry a word is **prepared and not applied** —
 * `database/migrations/_j74_pending/`, outside the migrator's reach by file extension, the same
 * convention `_sec13_pending` uses. **No production row count is offered**, because this session has
 * no production access and a dev-fixture count would be a number about the fixture.
 *
 * `test_the_prepared_migration_is_not_runnable` is what stops that staying true only by accident.
 */
class J74LegacyBackorderNullMeasurementTest extends SecurityTestCase
{
    use RefreshDatabase;

    /** The four shapes whose behaviour this change moves. Named once, used by three cases. */
    private const SHAPES_NOBODY_CHOSE = [null, '', '0', 'nope'];

    /** The two shapes that are explicit permission and must keep overselling. */
    private const SHAPES_PERMITTING = [BackorderPolicy::NOTIFY_CUSTOMER, BackorderPolicy::ALLOW];

    /**
     * A merchant with a store whose id is nobody else's.
     *
     * Store 1 is burned first for the reason `PlatformUploaderDoorsTest::aStoreWhoseIdIsNobodyElses()`
     * records: `getCurrentStore()` answers the literal 1 for a principal with an empty
     * `current_store`, so a store under test that IS store 1 collapses several distinct numbers into
     * one and a wrong-tenant mutant survives.
     *
     * @return array{merchant: User, store: \App\Models\Store}
     */
    private function tenant(): array
    {
        $decoy = $this->makeMerchant();
        $this->makeStore($decoy);

        [$merchant, $store] = $this->makeTenant();

        return ['merchant' => User::find($merchant->id), 'store' => $store];
    }

    /**
     * @param  mixed  $backorder
     * @param  int    $trackStock  1 counts units, 0 does not — the compatibility axis
     */
    private function product($store, User $merchant, $backorder, int $trackStock = 1, int $stock = 1): Product
    {
        return Product::forceCreate([
            'name' => 'Scarf',
            'slug' => 'scarf-' . uniqid(),
            'description' => 'x',
            'price' => 10,
            'track_stock' => $trackStock,
            'trending' => 0,
            'stock_status' => 'in_stock',
            'product_stock' => $stock,
            'status' => 1,
            'variant_product' => 0,
            'stock_order_status' => $backorder,
            'store_id' => $store->id,
            'created_by' => $merchant->id,
        ]);
    }

    /** Read raw: `Product` and `ProductVariant` are `Cachable`, so an Eloquent read can serve a
       pre-write instance. The figure that matters is the one in the table. */
    private function storedStock(int $productId): ?int
    {
        $value = \DB::table('products')->where('id', $productId)->value('product_stock');

        return $value === null ? null : (int) $value;
    }

    private function storedVariantStock(int $variantId): ?int
    {
        $value = \DB::table('product_variants')->where('id', $variantId)->value('stock');

        return $value === null ? null : (int) $value;
    }

    // ═════════════════════════════════════════════════════════════════ THE CHANGE, AS A FIGURE

    /**
     * THE FOUR SHAPES THAT USED TO OVERSELL NOW REFUSE, AND THE UNITS DO NOT MOVE.
     *
     * The stock figure is asserted as well as the outcome string, because a refusal that still
     * decremented would satisfy the string and oversell the shop anyway — and the conditional
     * `UPDATE ... WHERE product_stock >= ?` is exactly the kind of change where "zero rows affected"
     * and "the row is unchanged" could come apart.
     */
    public function test_a_tracked_row_nobody_chose_for_no_longer_oversells(): void
    {
        $f = $this->tenant();
        $service = app(ProductStockService::class);

        foreach (self::SHAPES_NOBODY_CHOSE as $stored) {
            $product = $this->product($f['store'], $f['merchant'], $stored);

            $outcome = $service->decrementProductStock($product, 5);

            $this->assertSame(
                ProductStockService::INSUFFICIENT,
                $outcome['reason'],
                'a tracked product whose stock_order_status is ' . var_export($stored, true)
                . ' still oversold. At the base commit this answered `applied` with remaining -4; '
                . 'INV-004 is "prevent selling above available by default".'
            );

            $this->assertSame(
                1,
                $this->storedStock((int) $product->id),
                'the outcome said `insufficient_stock` and the stored figure moved anyway, for '
                . var_export($stored, true) . ' — so the refusal is a label and not a guard'
            );
        }
    }

    /**
     * THE CONTROL THAT PROVES THE CASE ABOVE IS NOT MEASURING A BROKEN SERVICE.
     *
     * A service that refused everything would satisfy every assertion above. This drives a
     * decrement the guard must ALLOW — enough stock, same fixture shape — and asserts the figure
     * moved. Without it, "nothing oversold" is also what a service that decrements nothing produces.
     */
    public function test_the_same_rows_still_sell_within_their_recorded_stock(): void
    {
        $f = $this->tenant();
        $service = app(ProductStockService::class);

        foreach (self::SHAPES_NOBODY_CHOSE as $stored) {
            $product = $this->product($f['store'], $f['merchant'], $stored, 1, 9);

            $outcome = $service->decrementProductStock($product, 4);

            $this->assertSame(
                ProductStockService::APPLIED,
                $outcome['reason'],
                'a tracked product with 9 in stock refused an order for 4 — the guard is refusing '
                . 'ordinary sales, not just oversells, for ' . var_export($stored, true)
            );

            $this->assertSame(
                5,
                $this->storedStock((int) $product->id),
                'the units did not actually leave for ' . var_export($stored, true)
            );
        }
    }

    // ═════════════════════════════════════════════════════════════════ WHAT MUST NOT CHANGE

    /** The backorder feature is preserved verbatim: explicit permission still oversells to -4. */
    public function test_an_explicitly_permitted_backorder_still_oversells(): void
    {
        $f = $this->tenant();
        $service = app(ProductStockService::class);

        foreach (self::SHAPES_PERMITTING as $stored) {
            $product = $this->product($f['store'], $f['merchant'], $stored);

            $outcome = $service->decrementProductStock($product, 5);

            $this->assertSame(
                ProductStockService::APPLIED,
                $outcome['reason'],
                'the merchant explicitly permitted a backorder with ' . $stored . ' and the sale was '
                . 'refused. That removes a shipped merchant-facing feature, which the owner\'s '
                . 'standing frame forbids.'
            );

            $this->assertSame(
                -4,
                $this->storedStock((int) $product->id),
                'the figure is not the one measured at the base commit (-4) for ' . $stored
            );
        }
    }

    /** `not_allow` refused before this change and refuses after it. */
    public function test_the_explicit_refusal_is_unchanged(): void
    {
        $f = $this->tenant();
        $product = $this->product($f['store'], $f['merchant'], BackorderPolicy::NOT_ALLOW);

        $this->assertSame(
            ProductStockService::INSUFFICIENT,
            app(ProductStockService::class)->decrementProductStock($product, 5)['reason'],
            'the one word that refused before must still refuse'
        );

        $this->assertSame(1, $this->storedStock((int) $product->id));
    }

    /**
     * THE COMPATIBILITY CLAUSE, MEASURED AT THE REAL DECREMENT.
     *
     * An untracked product (`track_stock = 0`) does not maintain `product_stock`; its availability
     * is `stock_status == 'out_of_stock'`. Every shape must still decrement, because applying the
     * `>= ?` predicate to that column would stop every sale of every untracked product on the
     * platform — the shipped-functionality removal the ruling's last sentence governs.
     */
    public function test_an_untracked_product_is_not_newly_refused_at_the_real_decrement(): void
    {
        $f = $this->tenant();
        $service = app(ProductStockService::class);

        foreach ([null, BackorderPolicy::UNTRACKED, '0'] as $stored) {
            $product = $this->product($f['store'], $f['merchant'], $stored, 0);

            $outcome = $service->decrementProductStock($product, 5);

            $this->assertSame(
                ProductStockService::APPLIED,
                $outcome['reason'],
                'an UNTRACKED product with stock_order_status ' . var_export($stored, true)
                . ' was refused. product_stock is not the figure that governs its availability, so '
                . 'this refusal stops a sale the merchant never asked to have stopped.'
            );

            $this->assertSame(
                -4,
                $this->storedStock((int) $product->id),
                'the untracked path must behave exactly as it did before this change'
            );
        }
    }

    /**
     * A VARIANT IS NOT AN UNTRACKED PRODUCT, DRIVEN AT THE VARIANT DECREMENT.
     *
     * The variant method is a separate code path with its own `mustNotOversell()` call, and
     * `product_variants` carries no `track_stock` column — so if the untracked clause were keyed on
     * `(int) ($row->track_stock ?? null) === 0` this case would oversell and
     * `test_a_tracked_row_nobody_chose_for_no_longer_oversells` would still pass, because it drives
     * products only.
     */
    public function test_a_variant_with_no_recorded_choice_no_longer_oversells(): void
    {
        $f = $this->tenant();
        $product = $this->product($f['store'], $f['merchant'], BackorderPolicy::NOT_ALLOW);

        $variant = ProductVariant::forceCreate([
            'product_id' => $product->id,
            'variant' => 'S-Red',
            'sku' => 'sku-' . uniqid(),
            'price' => 10,
            'stock' => 1,
            'store_id' => $f['store']->id,
            'stock_order_status' => null,
        ]);

        $this->assertNull(
            \DB::table('product_variants')->where('id', $variant->id)->value('stock_order_status'),
            'premise: the variant row really holds NULL, or this case measures something else'
        );

        $this->assertFalse(
            \Illuminate\Support\Facades\Schema::hasColumn('product_variants', 'track_stock'),
            'premise: product_variants must have NO track_stock column. If one is ever added, the '
            . 'untracked clause starts applying to variants and this case must be re-read rather '
            . 'than kept passing.'
        );

        $outcome = app(ProductStockService::class)->decrementVariantStock($variant, 5);

        $this->assertSame(
            ProductStockService::INSUFFICIENT,
            $outcome['reason'],
            'a variant holding NULL oversold. An absent track_stock column must not be read as '
            . '"this row does not count stock".'
        );

        $this->assertSame(1, $this->storedVariantStock((int) $variant->id));

        $permitted = ProductVariant::forceCreate([
            'product_id' => $product->id,
            'variant' => 'M-Blue',
            'sku' => 'sku-' . uniqid(),
            'price' => 10,
            'stock' => 1,
            'store_id' => $f['store']->id,
            'stock_order_status' => BackorderPolicy::ALLOW,
        ]);

        $this->assertSame(
            ProductStockService::APPLIED,
            app(ProductStockService::class)->decrementVariantStock($permitted, 5)['reason'],
            'and a variant with explicit permission still oversells, so the case above is measuring '
            . 'the absent column rather than a variant path that refuses everything'
        );
    }

    /**
     * THE POST-CAPTURE WRITERS ARE UNAFFECTED, which is the shape that would otherwise abandon a
     * paid order.
     *
     * `$allowOversell = true` is passed only by a caller that has already taken the money, and
     * `ProductStockService`'s own docblock records why: dropping the guard there "restores the exact
     * pre-existing unguarded decrement rather than abandoning an order whose money is already
     * taken". This change must not reach that flag, or a stricter reader would start refusing
     * decrements for orders that are already paid — turning a stock question into a money one.
     */
    public function test_a_post_capture_writer_still_decrements_whatever_the_row_says(): void
    {
        $f = $this->tenant();
        $product = $this->product($f['store'], $f['merchant'], null);

        $outcome = app(ProductStockService::class)->decrementProductStock($product, 5, true);

        $this->assertSame(
            ProductStockService::OVERSOLD,
            $outcome['reason'],
            'a post-capture writer was refused. The money is already taken at that point, so a '
            . 'refusal there abandons a paid order rather than preventing an oversell.'
        );

        $this->assertSame(
            -4,
            $this->storedStock((int) $product->id),
            'and the units must still move, because the goods really were sold'
        );
    }

    // ═════════════════════════════════════════════════════════════════ THE PREPARED MIGRATION

    /**
     * THE BACKFILL IS PREPARED AND CANNOT RUN, ASSERTED RATHER THAN PROMISED.
     *
     * The ruling asks for *"a safe migration or compatibility policy"* and forbids silently
     * reinterpreting existing production records. Both are delivered: the compatibility policy is
     * `BackorderPolicy::permitsOversell()`'s untracked clause, and the migration exists as a draft
     * outside the migrator's reach. A `.php` file under `database/migrations/` RUNS on every
     * `RefreshDatabase`, so the extension is the control and this case is what keeps it one.
     */
    public function test_the_prepared_migration_is_not_runnable(): void
    {
        $directory = base_path('database/migrations/_j74_pending');

        $this->assertDirectoryExists(
            $directory,
            'the prepared migration the ruling asks for must exist, or the "or compatibility policy" '
            . 'half is the only half delivered and the report must say so'
        );

        $runnable = glob($directory . '/*.php') ?: [];

        $this->assertSame(
            [],
            $runnable,
            'a .php file under database/migrations/ is picked up by the migrator and would run on '
            . 'every test and every deployment. The prepared backfill must keep the .draft '
            . 'extension: ' . implode(', ', array_map('basename', $runnable))
        );

        $drafts = glob($directory . '/*.draft') ?: [];

        $this->assertNotSame([], $drafts, 'the directory exists and holds no draft, so nothing is prepared');

        foreach ($drafts as $draft) {
            $this->assertStringContainsString(
                'PREPARED, NOT APPLIED',
                (string) file_get_contents($draft),
                basename($draft) . ' does not say on its face that it has not been applied'
            );
        }
    }
}
