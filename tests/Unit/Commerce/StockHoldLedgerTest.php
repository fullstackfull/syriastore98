<?php

namespace Tests\Unit\Commerce;

use App\Services\Commerce\HoldBindingPreference;
use App\Services\StockHolds;
use App\Support\Commerce\HoldBindingPolicy;
use App\Support\Commerce\InventoryQuantities;
use App\Support\Commerce\SaleAvailability;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\StripsSourceComments;
use Tests\TestCase;

/**
 * `INV-002` — THE RESERVATION LEDGER: THE ARITHMETIC, THE EXPIRY, AND THE THREE THINGS IT MUST NOT
 * CHANGE.
 * =================================================================================================
 *
 * «مصدر موحد للكميات الفعلية والمحجوزة والمتاحة.» / *a single source for actual, reserved and
 * available quantities*, §04-B.
 *
 * -------------------------------------------------------------------------------------------------
 * THE CONTROL IS THE MOST IMPORTANT CASE IN THIS FILE
 * -------------------------------------------------------------------------------------------------
 *
 * {@see test_with_no_holds_available_is_exactly_what_it_was_before}. The whole slice is safe only
 * because the absence of holds is the pre-ledger behaviour EXACTLY — that is the condition the
 * instruction of 2026-12-06 states in those words, and it is what makes an additive dimension
 * additive rather than a silent change to every stock figure in the product. Asserted against the
 * arithmetic directly and against a real store, in both directions.
 *
 * AND THE SECOND IS A SOURCE CENSUS. {@see test_only_one_place_subtracts_a_held_figure} enumerates
 * the SAFE set — the one method allowed to subtract — rather than hunting for dangerous spellings,
 * which CLAUDE.md records as the census shape that is always short by the one nobody thought of. A
 * reservation ledger fails by DOUBLE-COUNTING, and the way it double-counts is a second reader doing
 * its own arithmetic.
 *
 * -------------------------------------------------------------------------------------------------
 * WHY THIS IS A `Tests\TestCase` AND NOT A BARE `PHPUnit\Framework\TestCase`
 * -------------------------------------------------------------------------------------------------
 *
 * `StockHolds` is a ledger: every method but {@see StockHolds::lineKey()} reads or writes a table,
 * so there is nothing to measure without a database. `RefreshDatabase` on SQLite `:memory:` is the
 * suite's own configuration. The RACE is NOT measured here and cannot be: `lockForUpdate()` compiles
 * to nothing on SQLite and each `:memory:` connection is a different database, so a concurrency test
 * here would pass for the wrong reason — the exact failure this project keeps hitting. It is proved
 * on a real server by `tests/Support/Security/bin/verify-inv002-stock-holds-on-mysql.php`.
 */
class StockHoldLedgerTest extends TestCase
{
    use RefreshDatabase;
    use StripsSourceComments;

    private const STORE = 4100;

    private const OTHER_STORE = 4200;

    /**
     * A stock-tracked product with an explicit backorder choice.
     *
     * `DB::table()` AND NOT `Product::create()`, measured rather than preferred: `created_by` and
     * `track_stock` are not on `Product`'s fillable set and both columns are NOT NULL, so `create()`
     * silently drops them and the INSERT fails.
     */
    private function product(int $storeId, int $stock, string $backorder = 'not_allow'): int
    {
        return DB::table('products')->insertGetId([
            'name' => 'P-' . uniqid(),
            'slug' => 'p-' . uniqid(),
            'price' => 10,
            'track_stock' => 1,
            'product_stock' => $stock,
            'stock_order_status' => $backorder,
            'store_id' => $storeId,
            'created_by' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * A VARIANT OF ONE PRODUCT, with its own stock figure and NO store of its own.
     *
     * `$storeId` DEFAULTS TO NULL ON PURPOSE. `product_variants.store_id` is `->nullable()` and the
     * merchant product form fills it (`ProductController` sets `getCurrentStore()` on the row), but
     * an importer or a legacy row need not — so reading that column as the tenant predicate would
     * make such a variant match every store. `StockHolds::lockedTarget()` takes the store from the
     * PARENT for that reason, and {@see test_a_variant_of_another_product_cannot_be_held} drives the
     * NULL shape because it is the one where the defect is reachable.
     *
     * **A MEASURED ASYMMETRY, RECORDED RATHER THAN QUIETLY CHANGED (2026-12-06):**
     * `InventoryQuantities::recordedFor()` keys a variant on the variant's OWN `store_id`, so a
     * legacy row with NULL there can be HELD (the parent proves the tenant) and still reads
     * `recorded = 0`, `exists = false`. That predicate belongs to the 2026-12-04 projection slice,
     * not to this one, and widening it would change a figure for existing data — which CLAUDE.md §2
     * puts in the escalate set. It is a named residual on the `INV-002` row; the figures case below
     * therefore uses a variant shaped the way the product form writes one.
     */
    private function variant(int $productId, int $stock, ?int $storeId = null, ?string $backorder = null): int
    {
        return DB::table('product_variants')->insertGetId([
            'product_id' => $productId,
            'variant' => 'v-' . uniqid(),
            'sku' => 's-' . uniqid(),
            'price' => 10,
            'stock' => $stock,
            'stock_order_status' => $backorder,
            'store_id' => $storeId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /** @return array{0:string,1:array<string,mixed>} the outcome and the hold that was asked for */
    private function hold(int $storeId, int $productId, int $quantity, array $overrides = []): string
    {
        return StockHolds::place(array_merge([
            'store_id' => $storeId,
            'product_id' => $productId,
            'quantity' => $quantity,
            'holder_type' => StockHolds::HOLDER_MERCHANT_COMMITMENT,
            'holder_id' => 'ref-' . $productId,
            'expires_at' => now()->addDays(5)->format('Y-m-d'),
        ], $overrides));
    }

    // ──────────────────────────────────────────────────────────────── THE CONTROL, AND THE CENSUS

    public function test_with_no_holds_available_is_exactly_what_it_was_before(): void
    {
        foreach ([-7, -1, 0, 1, 3, 99] as $recorded) {
            $this->assertSame(
                max(0, $recorded),
                InventoryQuantities::availableUnits($recorded),
                'the available figure changed for a store with NO holds, at recorded = ' . $recorded
                . '. The whole slice is additive only because the absence of holds is the pre-ledger '
                . 'behaviour exactly, which is the condition the instruction states in those words'
            );
        }

        $product = $this->product(self::STORE, 5);

        $this->assertSame(0, StockHolds::heldFor(self::STORE, $product),
            'a store that has reserved nothing reads a non-zero held figure');
        $this->assertSame([], StockHolds::heldAcross(self::STORE));

        $figures = InventoryQuantities::forProduct(self::STORE, $product);

        $this->assertSame(5, $figures['recorded']);
        $this->assertSame(5, $figures['available']);
        $this->assertSame(0, $figures['held']);
    }

    /**
     * THE SAFE SET IS ENUMERATED, NOT THE DANGEROUS ONE.
     *
     * One method may subtract a held figure. Every other reader asks it. The census is over
     * comment-stripped source, because three of these files carry prose about the subtraction while
     * explaining where it lives — the census-reads-comments trap CLAUDE.md records being hit eight
     * times, twice in a paragraph that was warning about it.
     */
    public function test_only_one_place_subtracts_a_held_figure(): void
    {
        $theOnePlace = 'app/Support/Commerce/InventoryQuantities.php';

        $this->assertStringContainsString(
            'max(0, $recorded - max(0, $held))',
            $this->sourceWithoutComments($theOnePlace),
            'the one subtraction is no longer where every reader calls it'
        );

        foreach ([
            'app/Services/StockHolds.php',
            'app/Services/ProductStockService.php',
            'app/Support/Commerce/SaleAvailability.php',
            'app/Http/Controllers/StockHoldController.php',
            'app/Http/Controllers/InventoryController.php',
        ] as $relative) {
            $source = $this->sourceWithoutComments($relative);

            foreach (['- $held', '-$held', '- $hold', 'recorded - ', 'product_stock - '] as $arithmetic) {
                $this->assertStringNotContainsString(
                    $arithmetic,
                    $source,
                    $relative . ' subtracts a held or recorded figure itself. A reservation ledger '
                    . 'fails by DOUBLE-COUNTING, and the way it double-counts is a second reader '
                    . 'doing its own arithmetic: `InventoryQuantities::availableUnits()` is the one '
                    . 'place, and every other reader asks it'
                );
            }
        }

        /*
         * ──────────────────────────────────────────────────────────────────────────────────────
         * `D-05` ADDED A SECOND SUBTRACTION, IN SQL, AND THE SPELLING LIST ABOVE DID NOT NOTICE.
         * ──────────────────────────────────────────────────────────────────────────────────────
         *
         * `ProductStockService::gate()` now builds `<column> - (<subquery>) >= ?` for a store whose
         * reservations bind. **IT PASSES EVERY CHECK ABOVE BY ACCIDENT**: the column name is a
         * variable, so the stripped source holds `$column . ' - ('` and never the literal
         * `product_stock - ` the list hunts for. That is this project's own recorded census hazard —
         * a list of dangerous SPELLINGS is always short by the one nobody thought of — arriving in
         * the census that warns about it, so the second subtraction is DECLARED here rather than
         * left to be discovered.
         *
         * WHY IT IS NOT THE DOUBLE-COUNT THIS CASE EXISTS TO STOP, which is the question that
         * decides whether it may exist at all. `availableUnits()` subtracts to produce a FIGURE
         * that is then published to screens and payloads; the gate subtracts inside a PREDICATE
         * whose only output is whether one UPDATE wrote a row. Neither consumes the other's answer,
         * so there is no chain along which a held unit can be counted twice — which is exactly what
         * two readers each deriving `available` and then subtracting again would be. And it cannot
         * be routed through `availableUnits()` instead: a figure read in PHP and then used as a
         * write predicate is the coupon-cap shape `CLAUDE.md` section 1 measured writing 8
         * redemptions of a coupon capped at 1.
         *
         * SO THE ASSERTION IS A KEYED ONE AND NOT A SPELLING ONE. The embedded form must be present
         * in the method that owns it, and the method must still be the only place the embedded
         * query is used — so moving it, copying it, or replacing it with a read-then-compare all
         * turn this red.
         */
        $service = $this->sourceWithoutComments('app/Services/ProductStockService.php');

        $this->assertStringContainsString(
            "\$column . ' - (' . \$binding->toSql() . ') >= ?'",
            $service,
            'THE GATE\'S SUBTRACTION MOVED OR CHANGED SHAPE. `D-05` requires the binding sum to be '
            . 'embedded in the UPDATE\'s own WHERE rather than read first: a figure read in PHP and '
            . 'then used as a write predicate is the measured coupon-cap failure, where '
            . 'lockForUpdate() on the parent row followed by plain counts wrote MORE duplicates '
            . 'than no guard at all'
        );

        $this->assertSame(
            1,
            substr_count($service, 'bindingHeldQuery('),
            'the embedded binding subquery is used in more than one place in the stock service, or '
            . 'in none. One caller, one predicate: a second one would be a second gate, and a gate '
            . 'that disagrees with the other half of itself sells a promised unit on one path and '
            . 'refuses an unpromised one on the other'
        );

        $this->assertStringNotContainsString(
            'bindingHeldQuery(',
            $this->sourceWithoutComments('app/Support/Commerce/SaleAvailability.php'),
            'the SCREEN is using the gate\'s embedded form. `StockHolds::bindingHeldFor()` is the '
            . 'reader for a label and `bindingHeldQuery()` is for a predicate; the embedded builder '
            . 'carries a raw projection a display path has no use for, and the distinction is what '
            . 'keeps the raw fragment to the one method that needs it'
        );
    }

    public function test_a_negative_held_figure_can_never_add_availability(): void
    {
        $this->assertSame(
            3,
            InventoryQuantities::availableUnits(3, -5),
            'a negative held figure ADDED availability. No writer can produce one -- the column is '
            . 'UNSIGNED and place() refuses it in PHP too -- but the clamp is the direction that '
            . 'oversells if it is ever wrong'
        );
    }

    // ───────────────────────────────────────────────────────────────────── THE ARITHMETIC AND THE DOOR

    public function test_a_hold_lowers_what_is_free_without_touching_the_stock_column(): void
    {
        $product = $this->product(self::STORE, 10);

        $this->assertSame('', $this->hold(self::STORE, $product, 4), 'the hold was refused');

        $this->assertSame(4, StockHolds::heldFor(self::STORE, $product));

        $figures = InventoryQuantities::forProduct(self::STORE, $product);

        $this->assertSame(6, $figures['available'], 'available is not recorded minus held');
        $this->assertSame(4, $figures['held']);

        $this->assertSame(
            10,
            (int) DB::table('products')->where('id', $product)->value('product_stock'),
            'placing a hold WROTE THE STOCK COLUMN. `products.product_stock` is the single '
            . 'authoritative sellable total and the four mutation methods of ProductStockService are '
            . 'its only writers; a ledger that moved it would be a second stock engine'
        );
    }

    public function test_the_held_units_are_not_counted_as_physically_gone(): void
    {
        $product = $this->product(self::STORE, 10);
        $this->hold(self::STORE, $product, 4);

        $figures = InventoryQuantities::forProduct(self::STORE, $product);

        $this->assertSame(
            10,
            $figures['on_hand'],
            'a hold was taken off `on_hand`. A hold is a PROMISE: the goods are still physically in '
            . 'the shop, so subtracting them would put units on a shelf-count that are standing '
            . 'right there. That is why `held` is its own figure and not added to `reserved`'
        );

        $this->assertSame(0, $figures['reserved'],
            '`reserved` means units on orders that already took stock and whose goods provably have '
            . 'not left. Merging the hold into it would make one figure answer two questions');
    }

    public function test_a_second_hold_cannot_claim_what_the_first_already_holds(): void
    {
        $product = $this->product(self::STORE, 5);

        $this->assertSame('', $this->hold(self::STORE, $product, 5, ['holder_id' => 'first']));

        $this->assertSame(
            StockHolds::NOT_ENOUGH_AVAILABLE,
            $this->hold(self::STORE, $product, 1, ['holder_id' => 'second']),
            'a second justification was granted units the first already holds, so the ledger '
            . 'promises the same unit twice'
        );

        $this->assertSame(5, StockHolds::heldFor(self::STORE, $product));
    }

    public function test_re_placing_the_same_hold_replaces_it_rather_than_adding(): void
    {
        $product = $this->product(self::STORE, 5);

        $this->hold(self::STORE, $product, 3, ['holder_id' => 'order-9']);
        $this->assertSame('', $this->hold(self::STORE, $product, 3, ['holder_id' => 'order-9']),
            'a retried hold for the same justification was refused as though it were a second claim');

        $this->assertSame(
            3,
            StockHolds::heldFor(self::STORE, $product),
            'a retried checkout, a double-submitted form or a redelivered webhook DOUBLED the held '
            . 'quantity. The merchant then cannot sell stock they physically have, and nothing is '
            . 'missing anywhere to find'
        );

        $this->assertSame(1, DB::table('product_stock_holds')->count());

        /* AND THE SAME HOLDER MAY RAISE ITS OWN HOLD TO THE WHOLE STOCK, because its existing units
           are excluded from the headroom: counting them would refuse a merchant stock they hold. */
        $this->assertSame('', $this->hold(self::STORE, $product, 5, ['holder_id' => 'order-9']));
        $this->assertSame(5, StockHolds::heldFor(self::STORE, $product));
    }

    public function test_a_product_that_permits_backorders_may_be_held_past_zero(): void
    {
        $strict = $this->product(self::STORE, 1, 'not_allow');
        $permissive = $this->product(self::STORE, 1, 'allow');

        $this->assertSame(StockHolds::NOT_ENOUGH_AVAILABLE, $this->hold(self::STORE, $strict, 4));

        $this->assertSame(
            '',
            $this->hold(self::STORE, $permissive, 4),
            'a product whose merchant EXPLICITLY permitted backorders refused a hold past its stock. '
            . 'Whether units may be held beyond what is recorded is the same question as whether '
            . 'they may be SOLD beyond it, so it is asked in the same place -- '
            . 'BackorderPolicy::permitsOversell(), which J74 governs'
        );
    }

    public function test_a_legacy_row_with_no_stated_choice_refuses_a_hold_past_its_stock(): void
    {
        $legacy = $this->product(self::STORE, 1, '');

        $this->assertSame(
            StockHolds::NOT_ENOUGH_AVAILABLE,
            $this->hold(self::STORE, $legacy, 4),
            'a row nobody chose for was treated as permission to hold past zero. J74: overselling '
            . 'must require EXPLICIT permission, and the absence of a decision is not one'
        );
    }

    // ────────────────────────────────────────────────────────────── EXPIRY, ON READ AND NOWHERE ELSE

    public function test_a_hold_stops_counting_the_moment_it_lapses_with_no_sweep(): void
    {
        $product = $this->product(self::STORE, 10);
        $this->hold(self::STORE, $product, 4);

        $this->assertSame(4, StockHolds::heldFor(self::STORE, $product), 'premise: nothing was held');

        $this->travel(6)->days();

        $this->assertSame(
            0,
            StockHolds::heldFor(self::STORE, $product),
            'a lapsed hold is still counted, so a merchant\'s stock stays withheld until somebody '
            . 'notices. Expiry is honoured ON READ precisely so that no cron, no job and no '
            . 'migration can be the thing that is not running'
        );

        $this->assertSame(10, InventoryQuantities::forProduct(self::STORE, $product)['available']);

        $this->assertSame(
            1,
            DB::table('product_stock_holds')->count(),
            'the row was deleted. "It lapsed" and "there was never a hold" are different facts and a '
            . 'merchant asking where their stock went needs the first'
        );
    }

    public function test_a_hold_with_no_expiry_counts_as_expired_and_not_as_forever(): void
    {
        $product = $this->product(self::STORE, 10);

        /* WRITTEN STRAIGHT INTO THE LEDGER, because place() refuses a hold with no expiry -- which
           is the point: this row is one only a hand-edited database or a future schema change could
           produce, and the read must fail SAFE for it. */
        DB::table('product_stock_holds')->insert([
            'store_id' => self::STORE,
            'product_id' => $product,
            'variant_id' => null,
            'line_key' => StockHolds::lineKey($product),
            'quantity' => 4,
            'holder_type' => StockHolds::HOLDER_MERCHANT_COMMITMENT,
            'holder_id' => 'no-expiry',
            'expires_at' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->assertSame(
            0,
            StockHolds::heldFor(self::STORE, $product),
            'a hold with no expiry withholds stock FOREVER. The column is nullable only because a '
            . '`timestamp NOT NULL` with no default is promoted to ON UPDATE CURRENT_TIMESTAMP on a '
            . 'server with explicit_defaults_for_timestamp off, so the read must treat NULL as '
            . 'expired -- the direction that releases stock rather than withholding it'
        );
    }

    public function test_an_expiry_must_be_a_real_future_day_within_the_horizon(): void
    {
        $product = $this->product(self::STORE, 10);

        $this->assertSame(StockHolds::NO_EXPIRY, $this->hold(self::STORE, $product, 1, ['expires_at' => '']));
        $this->assertSame(StockHolds::NO_EXPIRY, $this->hold(self::STORE, $product, 1, ['expires_at' => null]));
        $this->assertSame(
            StockHolds::EXPIRY_IN_THE_PAST,
            $this->hold(self::STORE, $product, 1, ['expires_at' => now()->subDay()->format('Y-m-d')])
        );
        $this->assertSame(
            StockHolds::EXPIRY_TOO_FAR_AHEAD,
            $this->hold(self::STORE, $product, 1, [
                'expires_at' => now()->addDays(StockHolds::MAX_DAYS + 2)->format('Y-m-d'),
            ])
        );
        /* THE LOOSE PARSER ANSWERS 3 MARCH FOR THIS, so a merchant's typo would become a different
           expiry than the one they read back. The round-trip comparison refuses it. */
        $this->assertSame(StockHolds::MALFORMED, $this->hold(self::STORE, $product, 1, ['expires_at' => '2099-02-31']));
        $this->assertSame(StockHolds::MALFORMED, $this->hold(self::STORE, $product, 1, ['expires_at' => 'whenever']));

        $this->assertSame(0, DB::table('product_stock_holds')->count(),
            'a refused hold wrote a row anyway');
    }

    public function test_a_date_expiry_lasts_the_whole_day_the_merchant_named(): void
    {
        $product = $this->product(self::STORE, 10);
        $tomorrow = now()->addDay()->format('Y-m-d');

        $this->assertSame('', $this->hold(self::STORE, $product, 2, ['expires_at' => $tomorrow]));

        $this->travelTo(now()->addDay()->setTime(14, 0));

        $this->assertSame(
            2,
            StockHolds::heldFor(self::STORE, $product),
            'a hold kept "until tomorrow" ended at midnight, i.e. the moment that day began. A date '
            . 'input posts a day, so the expiry is the END of it'
        );
    }

    // ────────────────────────────────────────────────────────── RELEASE, AND WHAT THE SALE CONSUMES

    public function test_releasing_a_hold_frees_the_units_and_leaves_the_record(): void
    {
        $product = $this->product(self::STORE, 10);
        $this->hold(self::STORE, $product, 4, ['holder_id' => 'order-11']);

        $this->assertSame(
            1,
            StockHolds::release(self::STORE, StockHolds::HOLDER_MERCHANT_COMMITMENT, 'order-11'),
            'the release found nothing, so the event that ends a hold cannot end it'
        );

        $this->assertSame(0, StockHolds::heldFor(self::STORE, $product));
        $this->assertSame(1, DB::table('product_stock_holds')->whereNotNull('released_at')->count());

        $this->assertSame(
            0,
            StockHolds::release(self::STORE, StockHolds::HOLDER_MERCHANT_COMMITMENT, 'order-11'),
            'a retried release reported work it did not do'
        );
    }

    public function test_an_applied_decrement_releases_the_hold_it_consumed(): void
    {
        $product = $this->product(self::STORE, 10);

        $this->hold(self::STORE, $product, 4, [
            'holder_type' => StockHolds::HOLDER_ORDER_FULFILMENT,
            'holder_id' => 'order-77',
        ]);

        $service = new \App\Services\ProductStockService();
        $row = \App\Models\Product::withoutGlobalScopes()->find($product);

        $outcome = $service->decrementProductStock($row, 4, false, false, [
            'store_id' => self::STORE,
            'order_id' => 77,
            'hold_holder_type' => StockHolds::HOLDER_ORDER_FULFILMENT,
            'hold_holder_id' => 'order-77',
        ]);

        $this->assertTrue($outcome['applied'], 'premise: the decrement did not happen');

        $this->assertSame(
            0,
            StockHolds::heldFor(self::STORE, $product),
            'the hold SURVIVED the sale that consumed it. The units have now left the column, so a '
            . 'surviving hold subtracts them a SECOND time and the shop stops selling stock it has'
        );

        $this->assertSame(6, InventoryQuantities::forProduct(self::STORE, $product)['available']);
    }

    public function test_a_refused_decrement_leaves_the_hold_alone(): void
    {
        $product = $this->product(self::STORE, 2);

        $this->hold(self::STORE, $product, 2, [
            'holder_type' => StockHolds::HOLDER_ORDER_FULFILMENT,
            'holder_id' => 'order-88',
        ]);

        $service = new \App\Services\ProductStockService();
        $row = \App\Models\Product::withoutGlobalScopes()->find($product);

        $outcome = $service->decrementProductStock($row, 9, false, false, [
            'store_id' => self::STORE,
            'hold_holder_type' => StockHolds::HOLDER_ORDER_FULFILMENT,
            'hold_holder_id' => 'order-88',
        ]);

        $this->assertFalse($outcome['applied'], 'premise: the decrement was not refused');

        $this->assertSame(
            2,
            StockHolds::heldFor(self::STORE, $product),
            'a REFUSED decrement released the hold. The units were never taken, so whoever was '
            . 'promised them still is -- the same reason the warehouse sourcing beside it sits past '
            . 'the zero-rows return'
        );
    }

    public function test_a_decrement_that_names_no_holder_releases_nothing(): void
    {
        $product = $this->product(self::STORE, 10);
        $this->hold(self::STORE, $product, 4, ['holder_id' => 'somebody-else']);

        $service = new \App\Services\ProductStockService();
        $row = \App\Models\Product::withoutGlobalScopes()->find($product);

        $service->decrementProductStock($row, 1, false, false, ['store_id' => self::STORE]);

        $this->assertSame(
            4,
            StockHolds::heldFor(self::STORE, $product),
            'a caller that holds nothing released somebody else\'s hold. EVERY stock caller on the '
            . 'platform as it stands names no holder, so this is the case that makes the slice '
            . 'additive rather than a change to every existing checkout'
        );
    }

    // ─────────────────────────────────────────────────────────────────────────── TENANT ISOLATION

    public function test_another_stores_product_cannot_be_held(): void
    {
        $foreign = $this->product(self::OTHER_STORE, 10);

        $this->assertSame(
            StockHolds::FOREIGN_PRODUCT,
            $this->hold(self::STORE, $foreign, 1),
            'a foreign product was held, or it was reported as MISSING rather than as another '
            . 'store\'s -- two different facts'
        );

        $this->assertSame(StockHolds::UNKNOWN_PRODUCT, $this->hold(self::STORE, 99999999, 1));
        $this->assertSame(0, DB::table('product_stock_holds')->count());
    }

    /**
     * A VARIANT MUST BELONG TO THE PRODUCT THE HOLD NAMES.
     *
     * Added 2026-12-06 because `mutate-inv002-stock-holds.py` SURVIVED: deleting
     * `->where('product_id', $productId)` from `StockHolds::lockedTarget()` reddened nothing, so
     * the predicate that keeps a hold inside one product was written and measured by no case. A
     * variant id is caller-supplied, and with that clause gone a merchant could hold units of
     * ANOTHER store's variant by naming their own product beside it — the product passes the tenant
     * check and the variant is then read by id alone.
     *
     * The variant here carries `store_id` NULL, which is the shape that makes the defect reachable:
     * a nullable tenant column cannot be the predicate.
     */
    public function test_a_variant_of_another_product_cannot_be_held(): void
    {
        $mine = $this->product(self::STORE, 10);
        $theirs = $this->product(self::OTHER_STORE, 10);
        $theirVariant = $this->variant($theirs, 10);

        $outcome = $this->hold(self::STORE, $mine, 2, ['variant_id' => $theirVariant]);

        $this->assertSame(
            StockHolds::UNKNOWN_VARIANT,
            $outcome,
            'a variant belonging to another product -- in another store, with no store of its own '
            . 'on the row -- was held against a product in this one. The variant lookup must be '
            . 'keyed on the product the hold names, not on the id alone.'
        );

        $this->assertSame(0, StockHolds::heldFor(self::STORE, $mine, $theirVariant));
        $this->assertSame(0, StockHolds::heldFor(self::OTHER_STORE, $theirs, $theirVariant));
    }

    /**
     * A VARIANT'S OWN FIGURE IS WHAT A VARIANT HOLD IS CHECKED AND SUBTRACTED AGAINST.
     *
     * The second half of the same gap. `product_variants` has no `track_stock` column, so
     * `lockedTarget()` copies the parent's onto the row before `BackorderPolicy::permitsOversell()`
     * reads it — without that, an untracked product's variant would refuse a hold its parent allows.
     */
    public function test_a_variant_hold_lowers_the_variants_own_available_figure(): void
    {
        $product = $this->product(self::STORE, 10);
        $variant = $this->variant($product, 6, self::STORE);

        $this->assertSame('', $this->hold(self::STORE, $product, 4, ['variant_id' => $variant]));

        $this->assertSame(4, StockHolds::heldFor(self::STORE, $product, $variant));

        $figures = InventoryQuantities::forProduct(self::STORE, $product, $variant);

        $this->assertSame(6, $figures['recorded'], 'a hold must not move the recorded figure');
        $this->assertSame(2, $figures['available'], 'the variant available figure is 6 - 4');

        // The PARENT is untouched: its own ten units are a different line.
        $this->assertSame(0, StockHolds::heldFor(self::STORE, $product));
        $this->assertSame(10, InventoryQuantities::forProduct(self::STORE, $product)['available']);

        $this->assertSame(
            StockHolds::NOT_ENOUGH_AVAILABLE,
            $this->hold(self::STORE, $product, 3, [
                'variant_id' => $variant,
                'holder_id' => 'another-reference',
            ]),
            'the headroom on a variant hold must be the variant stock, not the parent product\'s'
        );
    }

    public function test_one_stores_holds_are_invisible_to_another(): void
    {
        $mine = $this->product(self::STORE, 10);
        $theirs = $this->product(self::OTHER_STORE, 10);

        $this->hold(self::STORE, $mine, 4);
        $this->hold(self::OTHER_STORE, $theirs, 7);

        $this->assertSame(4, StockHolds::heldFor(self::STORE, $mine));
        $this->assertSame(7, StockHolds::heldFor(self::OTHER_STORE, $theirs),
            'premise: the other store holds nothing, so this case is about nothing');

        $this->assertSame(0, StockHolds::heldFor(self::STORE, $theirs),
            'one store\'s held figure is answered for another store\'s product');

        $this->assertSame(
            [StockHolds::lineKey($mine) => 4],
            StockHolds::heldAcross(self::STORE),
            'the store-wide aggregate crosses tenants. `product_stock_holds` has no Eloquent model '
            . 'and no global scope, so the explicit store_id is the whole control'
        );

        $this->assertSame(
            0,
            StockHolds::release(self::OTHER_STORE, StockHolds::HOLDER_MERCHANT_COMMITMENT, 'ref-' . $mine),
            'one store released another store\'s hold, which would make the first store\'s promised '
            . 'units sellable with no record of who did it'
        );
        $this->assertSame(4, StockHolds::heldFor(self::STORE, $mine));
    }

    // ─────────────────────── `D-05`: WHETHER THE LEDGER IS THE SALE GATE IS THE STORE'S DECISION

    /**
     * THE PAGE AND THE GATE AGREE, FOR A STORE WHOSE RESERVATIONS DO NOT BIND.
     *
     * **THIS CASE USED TO BE UNCONDITIONAL AND ITS NAME SAID SO** — it was
     * `a_hold_does_not_change_what_the_shopper_is_told_or_what_the_gate_does`, and its message
     * argued that *"nothing in the ledger is in the sale gate's predicate"*. That was true until
     * `docs/development/AUTONOMOUS-DECISIONS-2026-12-06.md` `D-05` ruled that reservations DO bind,
     * per store. **IT IS INVERTED INTO A PAIR RATHER THAN DELETED**, which is the discipline this
     * file already applies to the census below it: the old behaviour is still reachable — it is what
     * a store that turns binding off gets — so the assertion that proved it keeps earning its place
     * instead of being replaced by its opposite.
     *
     * The property under test is the AGREEMENT, not either answer. A page that says *in stock*
     * while the gate refuses and a page that says *out of stock* while the gate accepts are the
     * same defect, and only one of the two is visible to a merchant testing their own shop.
     */
    public function test_a_hold_changes_neither_the_page_nor_the_gate_when_the_store_says_they_do_not_bind(): void
    {
        $product = $this->product(self::STORE, 3);
        $this->hold(self::STORE, $product, 3);

        $this->assertSame(
            '',
            HoldBindingPreference::remember(self::STORE, [
                StockHolds::HOLDER_MERCHANT_COMMITMENT => HoldBindingPolicy::DOES_NOT_BIND,
                StockHolds::HOLDER_ORDER_FULFILMENT => HoldBindingPolicy::DOES_NOT_BIND,
            ], 1),
            'PREMISE: the store could not record the choice this case is about'
        );

        $row = \App\Models\Product::withoutGlobalScopes()->find($product);

        $state = SaleAvailability::forRow($row, true);

        $this->assertSame(
            SaleAvailability::IN_STOCK,
            $state['state'],
            'a hold made the shopper\'s page say out of stock in a store that has said its '
            . 'reservations do NOT bind -- the page disagreeing with the thing that actually '
            . 'decides. `SaleAvailability` answers for the gate and must subtract exactly what the '
            . 'gate subtracts, which here is nothing'
        );
        $this->assertSame(3, $state['available']);

        $service = new \App\Services\ProductStockService();
        $outcome = $service->decrementProductStock($row, 3, false, false, ['store_id' => self::STORE]);

        $this->assertTrue(
            $outcome['applied'],
            'a hold FAILED a sale in a store that has said its reservations do not bind. The floor '
            . 'is the pre-`D-05` predicate, so such a store cannot be affected by the ruling at all'
        );
        $this->assertSame(
            0,
            (int) DB::table('products')->where('id', $product)->value('product_stock'),
            'the units did not leave the column, so the sale was not really applied'
        );
    }

    /**
     * `D-05` — A BINDING HOLD REFUSES THE SALE, AND THE PAGE SAYS SO FIRST.
     *
     * The decision's own stated ground: *"a ledger that never prevents a second sale of the same
     * unit is a reporting feature, not a reservation."*
     *
     * BOTH HALVES IN ONE CASE, DELIBERATELY. The gate refusing while the page still says *in stock*
     * is the worse of the two failures — the shopper gets as far as checkout and is refused with no
     * explanation on any screen — so the page is asserted BEFORE the gate, and the raw column is
     * asserted after, because "the refusal was reported" and "the units stayed" are different facts
     * and a service return value can only speak to the first.
     */
    public function test_a_binding_hold_refuses_the_sale_and_the_page_agrees(): void
    {
        $product = $this->product(self::STORE, 3);
        $this->hold(self::STORE, $product, 3);

        $this->assertSame(
            HoldBindingPolicy::BINDS,
            HoldBindingPreference::forStore(self::STORE)[StockHolds::HOLDER_MERCHANT_COMMITMENT],
            'PREMISE AND THE POINT OF THE DEFAULT: a store that has never opened the setting gets '
            . '`D-05`\'s answer, not the permissive one. Reading a missing document as "does not '
            . 'bind" would have made the ruling opt-in, which is `INV-004`\'s *by default* inverted'
        );

        $row = \App\Models\Product::withoutGlobalScopes()->find($product);

        $state = SaleAvailability::forRow($row, true);

        $this->assertSame(
            SaleAvailability::OUT_OF_STOCK,
            $state['state'],
            'the page offered a unit the gate will refuse. This is the disagreement the superseded '
            . 'version of this case warned about, arriving from the other side'
        );
        $this->assertSame(0, $state['available']);

        $service = new \App\Services\ProductStockService();
        $outcome = $service->decrementProductStock($row, 3, false, false, ['store_id' => self::STORE]);

        $this->assertFalse($outcome['applied'], 'a binding hold did not refuse the sale');
        $this->assertSame(\App\Services\ProductStockService::INSUFFICIENT, $outcome['reason']);
        $this->assertSame(
            3,
            (int) DB::table('products')->where('id', $product)->value('product_stock'),
            'THE ASSERTION THAT MATTERS: the refusal was reported AND the units stayed. A return '
            . 'value saying "not applied" over a column that moved would be the worst of both'
        );
    }

    /**
     * A BINDING HOLD NARROWS THE SALE RATHER THAN BLOCKING IT, which is the arithmetic and not a
     * flag.
     *
     * Five units on the shelf, two promised: three may be sold and the fourth may not. Asserted by
     * selling the three and then failing on one more, because a predicate that refused everything
     * whenever ANY hold existed would pass a test that only drove the refusal.
     */
    public function test_a_binding_hold_leaves_the_unpromised_units_sellable(): void
    {
        $product = $this->product(self::STORE, 5);
        $this->hold(self::STORE, $product, 2);

        $service = new \App\Services\ProductStockService();

        $row = \App\Models\Product::withoutGlobalScopes()->find($product);
        $this->assertSame(3, SaleAvailability::forRow($row, true)['available']);

        $this->assertTrue(
            $service->decrementProductStock($row, 3, false, false, ['store_id' => self::STORE])['applied'],
            'the three units nobody was promised could not be sold'
        );
        $this->assertSame(2, (int) DB::table('products')->where('id', $product)->value('product_stock'));

        $this->assertFalse(
            $service->decrementProductStock(
                \App\Models\Product::withoutGlobalScopes()->find($product),
                1,
                false,
                false,
                ['store_id' => self::STORE]
            )['applied'],
            'the promised units were sold to somebody else, which is the whole of what `D-05` forbids'
        );
        $this->assertSame(2, (int) DB::table('products')->where('id', $product)->value('product_stock'));
    }
    /**
     * THE VARIANT LIMB OF THE GATE, WHOSE STORE COMES FROM SOMEWHERE ELSE ENTIRELY.
     *
     * Found by self-applying `.claude/agents/tenant-authz-reviewer.md` to the `D-05` diff rather
     * than by a red test, which is the honest provenance: every other case here drives
     * {@see \App\Services\ProductStockService::decrementProductStock()}, and the variant limb
     * resolves its store by a DIFFERENT route — `product_variants.store_id` is nullable and
     * frequently NULL, so {@see \App\Services\ProductStockService::bindingHolds()} reads the PARENT
     * product's `store_id`. A gate that is correct for a product can therefore be wrong for a
     * variant, in the fail-open direction: a store id of 0 returns `null` and restores the pre-`D-05`
     * predicate, which would sell promised units with no error anywhere.
     *
     * SO THE FIRST ASSERTION IS THE PREMISE THAT MAKES THE REST MEAN ANYTHING: the variant's own
     * `store_id` is NULL in the table. Without it a reader cannot tell whether the gate found the
     * store on the variant or on its parent, and the case would pass either way — the shape
     * CLAUDE.md calls a test that passes for the wrong reason.
     *
     * THE THIRD BLOCK IS THE ONE THAT PROVES THE *PER-STORE DOCUMENT* WAS READ and not merely a
     * default: the same sale, the same NULL variant, succeeds once this store says reservations do
     * not bind. A `bindingTypesFor()` keyed on the wrong store would answer `D-05`'s defaults and
     * refuse.
     */
    public function test_a_binding_hold_refuses_a_variant_sale_and_the_store_comes_from_the_parent(): void
    {
        $product = $this->product(self::STORE, 0);
        $variant = $this->variant($product, 5, null, 'not_allow');

        $this->assertNull(
            DB::table('product_variants')->where('id', $variant)->value('store_id'),
            'PREMISE: this case is only evidence about the parent lookup while the variant itself '
            . 'carries no store. A fixture that filled the column would prove nothing about which '
            . 'of the two rows the gate read'
        );

        $this->assertSame('', $this->hold(self::STORE, $product, 4, ['variant_id' => $variant]));

        $variantRow = \App\Models\ProductVariant::query()->find($variant);
        $productRow = \App\Models\Product::withoutGlobalScopes()->find($product);

        $state = SaleAvailability::forRow($variantRow, true, true, $productRow);
        $this->assertSame(
            1,
            $state['available'],
            'the shopper was offered units this store has already promised on a variant'
        );

        $service = new \App\Services\ProductStockService();

        $this->assertFalse(
            $service->decrementVariantStock($variantRow, 2, false, false, ['store_id' => self::STORE])['applied'],
            'THE DEFECT THIS CASE EXISTS FOR: four of five units are promised and two were sold. A '
            . 'store id read off the NULL variant column would be 0, which fails the gate open to '
            . 'the pre-`D-05` predicate and leaves no trace'
        );
        $this->assertSame(
            5,
            (int) DB::table('product_variants')->where('id', $variant)->value('stock'),
            'the refusal was reported and the units moved anyway'
        );

        $this->assertTrue(
            $service->decrementVariantStock(
                \App\Models\ProductVariant::query()->find($variant),
                1,
                false,
                false,
                ['store_id' => self::STORE]
            )['applied'],
            'the gate blocked the one unit nobody was promised, so it is refusing on the presence of '
            . 'a hold rather than on the arithmetic'
        );
        $this->assertSame(4, (int) DB::table('product_variants')->where('id', $variant)->value('stock'));

        HoldBindingPreference::remember(
            self::STORE,
            [StockHolds::HOLDER_MERCHANT_COMMITMENT => HoldBindingPolicy::DOES_NOT_BIND],
            1
        );

        $this->assertTrue(
            $service->decrementVariantStock(
                \App\Models\ProductVariant::query()->find($variant),
                4,
                false,
                false,
                ['store_id' => self::STORE]
            )['applied'],
            'THE PER-STORE DOCUMENT WAS NOT REACHED THROUGH THE PARENT. This store has said its '
            . 'reservations do not bind and the sale was still refused, which means the preference '
            . 'was looked up under some other store id -- or under none'
        );
        $this->assertSame(0, (int) DB::table('product_variants')->where('id', $variant)->value('stock'));
    }

    /**
     * `D-05` — AN EXPIRED HOLD BINDS NOTHING, AND THE DECISION NAMES THIS AS LOAD-BEARING.
     *
     * *"Expiry-on-read, where a hold with no expiry reads as expired, is load-bearing for this
     * decision and must not be weakened."* Once a hold can refuse a sale, a forgotten one would
     * make a product unsellable forever with no screen that explains it — a bookkeeping slip
     * becoming lost revenue. Driven through the ledger's own predicate by backdating the row,
     * because `StockHolds::place()` refuses a past expiry at the door.
     */
    public function test_an_expired_binding_hold_does_not_refuse_a_sale(): void
    {
        $product = $this->product(self::STORE, 2);
        $this->hold(self::STORE, $product, 2);

        $this->assertSame(2, StockHolds::heldFor(self::STORE, $product), 'PREMISE: the hold is live');

        DB::table('product_stock_holds')
            ->where('store_id', self::STORE)
            ->update(['expires_at' => now()->subDay()]);

        $this->assertSame(
            0,
            StockHolds::heldFor(self::STORE, $product),
            'PREMISE: expiry-on-read did not drop the lapsed hold, so this case would prove nothing'
        );

        $row = \App\Models\Product::withoutGlobalScopes()->find($product);

        $this->assertSame(SaleAvailability::IN_STOCK, SaleAvailability::forRow($row, true)['state']);
        $this->assertTrue(
            (new \App\Services\ProductStockService())
                ->decrementProductStock($row, 2, false, false, ['store_id' => self::STORE])['applied'],
            'a LAPSED reservation refused a sale, which would make a forgotten hold permanent'
        );
    }

    /**
     * `D-05` — THE SALE THAT CONSUMES A HOLD IS NOT REFUSED BY ITS OWN HOLD.
     *
     * The failure this guards is the one a reader of the gate will not predict: the merchant
     * promises two units, the fulfilment writer comes to take them, and a gate that counted the
     * sale's OWN hold against it refuses the sale the hold exists to guarantee. It would present as
     * *"out of stock"* on a line with units on the shelf.
     *
     * NO CALLER PASSES THESE KEYS TODAY — `StockHolds::releaseConsumed()` is a no-op for every
     * stock path on the platform, asserted elsewhere in this file — so this case is the only thing
     * standing between the next caller that does and a reservation that blocks its beneficiary.
     */
    public function test_the_sale_consuming_a_hold_is_not_refused_by_it(): void
    {
        $product = $this->product(self::STORE, 2);
        $this->hold(self::STORE, $product, 2);

        $row = \App\Models\Product::withoutGlobalScopes()->find($product);
        $service = new \App\Services\ProductStockService();

        $this->assertFalse(
            $service->decrementProductStock($row, 2, false, false, ['store_id' => self::STORE])['applied'],
            'PREMISE: without the consuming keys this sale IS refused, so the next assertion is '
            . 'measuring the exclusion and not an absent gate'
        );

        $this->assertTrue(
            $service->decrementProductStock(
                \App\Models\Product::withoutGlobalScopes()->find($product),
                2,
                false,
                false,
                [
                    'store_id' => self::STORE,
                    'hold_holder_type' => StockHolds::HOLDER_MERCHANT_COMMITMENT,
                    'hold_holder_id' => 'ref-' . $product,
                ]
            )['applied'],
            'the sale that the hold was placed FOR was refused by that hold'
        );

        $this->assertSame(0, (int) DB::table('products')->where('id', $product)->value('product_stock'));
        $this->assertSame(
            0,
            StockHolds::heldFor(self::STORE, $product),
            'the consumed hold outlived the sale, so its units would be subtracted a second time'
        );
    }

    /**
     * A BINDING HOLD IN ANOTHER STORE CANNOT REFUSE THIS STORE'S SALE.
     *
     * `product_stock_holds` has no Eloquent model and no global scope, so the explicit `store_id`
     * in `StockHolds::activeFor()` is the whole of the isolation — and this is the first slice in
     * which forgetting it would REFUSE A SALE rather than overstate a figure. A merchant losing
     * orders because another tenant reserved stock is a defect nobody would diagnose from their own
     * shop.
     */
    public function test_another_stores_binding_hold_does_not_refuse_this_stores_sale(): void
    {
        $mine = $this->product(self::STORE, 2);
        $theirs = $this->product(self::OTHER_STORE, 2);

        $this->hold(self::OTHER_STORE, $theirs, 2);

        $row = \App\Models\Product::withoutGlobalScopes()->find($mine);

        $this->assertSame(SaleAvailability::IN_STOCK, SaleAvailability::forRow($row, true)['state']);
        $this->assertTrue(
            (new \App\Services\ProductStockService())
                ->decrementProductStock($row, 2, false, false, ['store_id' => self::STORE])['applied'],
            'another store\'s reservation refused this store\'s sale'
        );
        $this->assertSame(
            2,
            StockHolds::heldFor(self::OTHER_STORE, $theirs),
            'and their hold was consumed by our sale, which is the same defect in the other direction'
        );
    }

    /**
     * A PRODUCT THAT PERMITS BACKORDERS HAS NO GATE FOR A RESERVATION TO BIND.
     *
     * The binding predicate is added INSIDE the caller's existing oversell condition, so a merchant
     * who has said *"sell past zero"* has already said the larger thing. Keeping that one decision
     * in one place is what stops `D-05` from quietly re-inverting `J74`.
     */
    public function test_a_product_that_permits_backorders_is_not_gated_by_a_hold(): void
    {
        $product = $this->product(self::STORE, 1, 'allow');
        $this->hold(self::STORE, $product, 1);

        $row = \App\Models\Product::withoutGlobalScopes()->find($product);

        $this->assertTrue(
            (new \App\Services\ProductStockService())
                ->decrementProductStock($row, 5, false, false, ['store_id' => self::STORE])['applied'],
            'a reservation gated a product whose merchant permits overselling, which re-inverts the '
            . 'owner\'s `J74` through a different door'
        );
    }

    public function test_an_unknown_holder_type_is_refused(): void
    {
        $product = $this->product(self::STORE, 10);

        $this->assertSame(
            StockHolds::UNKNOWN_HOLDER_TYPE,
            $this->hold(self::STORE, $product, 1, ['holder_type' => 'because_i_said_so']),
            'a hold with a justification outside the vocabulary was stored. A holder type no event '
            . 'recognises is a hold nothing will ever release'
        );
    }

    public function test_a_malformed_hold_is_refused_rather_than_coerced(): void
    {
        $product = $this->product(self::STORE, 10);

        foreach ([
            ['quantity' => 0],
            ['quantity' => -3],
            ['quantity' => '1e3'],
            ['quantity' => 'three'],
            ['holder_id' => ''],
            ['holder_id' => str_repeat('x', 65)],
            ['product_id' => 0],
        ] as $broken) {
            $this->assertSame(
                StockHolds::MALFORMED,
                $this->hold(self::STORE, $product, 1, $broken),
                'accepted: ' . json_encode($broken)
            );
        }

        /* `'1e3'` IS WHY `filter_var` AND NOT `is_numeric`: `is_numeric('1e3')` is true and
           `(int) '1e3'` is 1, so a quantity would arrive a thousand times smaller than it reads. */
        $this->assertSame(0, DB::table('product_stock_holds')->count());
    }

    public function test_the_vocabulary_declares_the_two_a_merchant_may_place(): void
    {
        $this->assertSame(
            [StockHolds::HOLDER_MERCHANT_COMMITMENT, StockHolds::HOLDER_ORDER_FULFILMENT],
            StockHolds::MERCHANT_HOLDER_TYPES
        );

        foreach (StockHolds::MERCHANT_HOLDER_TYPES as $type) {
            $this->assertContains($type, StockHolds::HOLDER_TYPES,
                'a merchant may place a holder type the ledger does not recognise');
        }

        $this->assertContains(StockHolds::HOLDER_CART_LINE, StockHolds::HOLDER_TYPES);
        $this->assertNotContains(
            StockHolds::HOLDER_CART_LINE,
            StockHolds::MERCHANT_HOLDER_TYPES,
            'a merchant can place a `cart_line` hold by hand. No door in this repository places one, '
            . 'so a cart event could later release units out from under a merchant who had promised '
            . 'them -- which is why the screen offers only the two they own'
        );
    }

    public function test_the_ledger_reports_its_own_absence_rather_than_answering_zero_silently(): void
    {
        $this->assertTrue(
            StockHolds::available(),
            'premise: the suite runs every migration, so the ledger exists here and the tests above '
            . 'measure a real table'
        );

        \Illuminate\Support\Facades\Schema::drop('product_stock_holds');

        $this->assertFalse(StockHolds::available());
        $this->assertSame(0, StockHolds::heldFor(self::STORE, 1));
        $this->assertSame([], StockHolds::heldAcross(self::STORE));
        $this->assertSame(
            StockHolds::LEDGER_UNAVAILABLE,
            StockHolds::place([
                'store_id' => self::STORE, 'product_id' => 1, 'quantity' => 1,
                'holder_type' => StockHolds::HOLDER_MERCHANT_COMMITMENT,
                'holder_id' => 'x', 'expires_at' => now()->addDay()->format('Y-m-d'),
            ]),
            'an installation without the ledger table reported a hold as PLACED. The migration is '
            . 'development-and-test only, so in production the table does not exist, and "nothing is '
            . 'held" is a different fact from "this installation cannot hold anything"'
        );
        $this->assertSame(0, StockHolds::release(self::STORE, StockHolds::HOLDER_MERCHANT_COMMITMENT, 'x'));
    }
}
