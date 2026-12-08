<?php

namespace Tests\Unit\Commerce;

use App\Services\StockHolds;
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

    /**
     * THE RESIDUAL THIS SLICE DECLARED ON 2026-12-06 AND THE COORDINATOR THEN ASSIGNED, CLOSED.
     *
     * `InventoryQuantities::recordedFor()` keyed a variant on `product_variants.store_id`, which is
     * `->nullable()`, while `StockHolds::lockedTarget()` confined the SAME variant through its
     * parent product. So a variant row written with no store of its own -- which other write paths
     * produce -- reported **0 recorded** on the merchant's screen while the ledger happily held
     * units against it. The coordinator's words: *"a wrong figure on a screen, not merely an
     * inconsistency"*. The fix confines through the parent, which is the predicate the holds path
     * already used.
     *
     * THE FIXTURE PASSES NO `store_id` FOR THE VARIANT ON PURPOSE -- that is the row that read 0,
     * and the case is worthless with a store on it. The case above this one carries a store, so
     * both shapes are now driven.
     */
    public function test_a_variant_with_no_store_of_its_own_still_reports_the_stock_it_has(): void
    {
        $product = $this->product(self::STORE, 10);
        $variant = $this->variant($product, 6);

        $this->assertNull(
            DB::table('product_variants')->where('id', $variant)->value('store_id'),
            'the fixture gave the variant a store, so this case cannot measure the defect it exists '
            . 'for -- the nullable column IS the premise'
        );

        $figures = InventoryQuantities::forProduct(self::STORE, $product, $variant);

        $this->assertSame(
            6,
            $figures['recorded'],
            'a variant with no store of its own reports no stock, so the merchant sees 0 for units '
            . 'that exist and the holds path can promise what the screen says is not there'
        );

        $this->assertSame('', $this->hold(self::STORE, $product, 4, ['variant_id' => $variant]));
        $this->assertSame(
            2,
            InventoryQuantities::forProduct(self::STORE, $product, $variant)['available'],
            'the two halves still disagree: the hold was accepted and the figure it is subtracted '
            . 'from is not the variant\'s own'
        );

        /* AND ANOTHER STORE STILL CANNOT READ IT. The variant table carries no store predicate now,
           so the confinement is entirely the parent's -- which is the thing to assert, because a
           predicate removed in the name of a fix is how an isolation defect arrives. */
        $this->assertSame(
            0,
            InventoryQuantities::forProduct(self::OTHER_STORE, $product, $variant)['recorded'],
            'another store read this variant\'s stock through its parent, so dropping the variant '
            . 'store predicate widened the read instead of correcting it'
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

    // ──────────────────────────────────────────── THE LEDGER IS THE SALE GATE'S PREDICATE NOW

    /**
     * INVERTED 2026-12-06, NOT DELETED, AND THE ORIGINAL ASSERTION IS KEPT AS THE OPT-OUT CASE.
     *
     * This method used to be called `test_a_hold_does_not_change_what_the_shopper_is_told_or_what_
     * the_gate_does` and it asserted, in terms, that *"nothing in the ledger is in the sale gate's
     * predicate, so a hold cannot refuse a checkout"*. That was the correct assertion for the
     * ledger as first built: making a hold bind is a change to stock business rules, which
     * `CLAUDE.md` §2 reserves to the owner, so it was escalated rather than taken.
     *
     * **THE COORDINATOR RULED ON 2026-12-06 THAT A HOLD BINDS**, with the reason: *"a ledger that
     * records reservations and never prevents a second sale of the same unit is a reporting feature
     * wearing a reservation's name"*. So the case is inverted to assert the ruling -- and the old
     * assertion survives verbatim in the third block below, because `StockHolds::BINDS_NOTHING` is
     * exactly the store that wanted the old behaviour and a merchant may choose it.
     */
    public function test_a_commitment_binds_the_sale_gate_and_the_opt_out_restores_the_old_behaviour(): void
    {
        $product = $this->product(self::STORE, 3);
        $this->hold(self::STORE, $product, 3);

        $row = \App\Models\Product::withoutGlobalScopes()->find($product);

        /* THE DEFAULT POLICY IS NOT STORED ANYWHERE: no `settings` row was written by the fixture,
           and a commitment binds all the same. `INV-004` is *prevent selling above available by
           default*, so an absent policy reads strict. */
        $this->assertSame(
            StockHolds::BINDS_COMMITMENTS,
            StockHolds::bindingPolicyFor(self::STORE),
            'the fallback policy is not the strict one, so a store that has never visited the '
            . 'screen would sell units it has promised'
        );

        $service = new \App\Services\ProductStockService();
        $outcome = $service->decrementProductStock($row, 3, false, false, ['store_id' => self::STORE]);

        $this->assertFalse(
            $outcome['applied'],
            'a hold did NOT refuse the sale of the units it promised, which is the whole of the '
            . 'coordinator\'s ruling of 2026-12-06'
        );
        $this->assertSame(
            \App\Services\ProductStockService::HELD_FOR_OTHERS,
            $outcome['reason'],
            'the refusal borrowed the empty-shelf reason. A unit held for somebody else is not out '
            . 'of stock and the shopper must not be told that it is'
        );
        $this->assertSame(
            3,
            (int) \App\Models\Product::withoutGlobalScopes()->find($product)->product_stock,
            'the refused sale moved the column anyway'
        );

        /* THE SALE THAT FULFILS THE HOLD IS NOT BLOCKED BY ITS OWN HOLD. Same units, same product,
           and the evidence names the hold -- the same two keys `releaseConsumed()` reads. */
        $itsOwnSale = $service->decrementProductStock($row, 3, false, false, [
            'store_id' => self::STORE,
            'hold_holder_type' => StockHolds::HOLDER_MERCHANT_COMMITMENT,
            'hold_holder_id' => 'ref-' . $product,
        ]);

        $this->assertTrue(
            $itsOwnSale['applied'],
            'the reservation refused the only sale it exists to protect, so an order whose units '
            . 'were reserved FOR it could never be fulfilled'
        );

        /* THE OPT-OUT, AND THIS IS THE ORIGINAL ASSERTION OF THIS CASE. A store on BINDS_NOTHING
           gets the pre-ruling gate exactly: the ledger reports and refuses nothing. */
        $second = $this->product(self::STORE, 3);
        $this->hold(self::STORE, $second, 3);

        $this->assertSame('', StockHolds::rememberBindingPolicy(self::STORE, StockHolds::BINDS_NOTHING, 1));

        $secondRow = \App\Models\Product::withoutGlobalScopes()->find($second);

        $this->assertTrue(
            $service->decrementProductStock($secondRow, 3, false, false, ['store_id' => self::STORE])['applied'],
            'a store that switched hold binding OFF was still refused, so the policy does nothing '
            . 'and the high-turnover shop the coordinator described cannot opt out'
        );
        $this->assertSame(
            3,
            StockHolds::heldFor(self::STORE, $second),
            'switching binding off released the holds. The policy decides what REFUSES a sale, not '
            . 'what is promised -- a store may promise units and still sell them'
        );
    }

    /**
     * THE SHOPPER IS TOLD, AND NOT TOLD THE WRONG THING. The coordinator's condition of 2026-12-06:
     * *"a unit held for someone else is not 'out of stock'"*.
     */
    public function test_the_shopper_facing_state_separates_a_promised_unit_from_an_empty_shelf(): void
    {
        $promised = $this->product(self::STORE, 3);
        $this->hold(self::STORE, $promised, 3);

        $row = \App\Models\Product::withoutGlobalScopes()->find($promised);

        /* WITHOUT THE FIGURE, NOTHING CHANGES. Every pre-existing call site passes no holds, so a
           listing is still one query per page rather than one per row, and reads as it always did. */
        $this->assertSame(
            SaleAvailability::IN_STOCK,
            SaleAvailability::forRow($row, true)['state'],
            'a call site that passes no held figure changed its answer, so every listing in the '
            . 'storefront just acquired a ledger query per row'
        );

        $withFigure = SaleAvailability::forRow($row, true, false, StockHolds::bindingHeldFor(self::STORE, $promised));

        $this->assertSame(
            SaleAvailability::HELD_FOR_OTHERS,
            $withFigure['state'],
            'the shopper was told the shelf is empty when the units are on it and promised'
        );
        $this->assertSame(0, $withFigure['available']);
        $this->assertFalse($withFigure['sellable']);
        $this->assertNotSame(
            SaleAvailability::label(SaleAvailability::OUT_OF_STOCK),
            SaleAvailability::label(SaleAvailability::HELD_FOR_OTHERS),
            'the two states print the same words, so the distinction the ruling asks for is not '
            . 'visible to the shopper even though the state exists'
        );

        /* AN EMPTY SHELF IS STILL AN EMPTY SHELF. Same method, no holds, nothing recorded. */
        $empty = $this->product(self::STORE, 0);
        $emptyRow = \App\Models\Product::withoutGlobalScopes()->find($empty);

        $this->assertSame(
            SaleAvailability::OUT_OF_STOCK,
            SaleAvailability::forRow($emptyRow, true, false, StockHolds::bindingHeldFor(self::STORE, $empty))['state'],
            'a product with nothing on the shelf now reads as held for other orders, which is the '
            . 'same conflation in the other direction'
        );
    }

    /**
     * A SPECULATIVE HOLD DOES NOT BIND, AND THE MERCHANT WHO WANTS IT TO CAN SAY SO.
     *
     * The classification is the coordinator's principle: a hold that represents a real customer
     * commitment binds by default; a basket nobody has committed to does not.
     */
    public function test_a_basket_hold_does_not_bind_unless_the_store_says_every_hold_binds(): void
    {
        $product = $this->product(self::STORE, 3);

        $this->assertSame('', $this->hold(self::STORE, $product, 3, [
            'holder_type' => StockHolds::HOLDER_CART_LINE,
            'holder_id' => 'basket-1',
        ]));

        $service = new \App\Services\ProductStockService();
        $row = \App\Models\Product::withoutGlobalScopes()->find($product);

        $this->assertSame(
            3,
            StockHolds::heldFor(self::STORE, $product),
            'a basket hold is not counted as promised at all, so the merchant cannot see it'
        );
        $this->assertSame(
            0,
            StockHolds::bindingHeldFor(self::STORE, $product),
            'a basket hold binds under the default policy, so an abandoned basket freezes stock for '
            . 'up to MAX_DAYS -- the failure the coordinator named for the high-turnover shop'
        );
        $this->assertTrue(
            $service->decrementProductStock($row, 3, false, false, ['store_id' => self::STORE])['applied'],
            'the same, measured at the gate rather than at the figure'
        );

        /* THE SCARCE-STOCK SHOP. One explicit act and a basket does hold a unit. */
        $second = $this->product(self::STORE, 3);
        $this->assertSame('', $this->hold(self::STORE, $second, 3, [
            'holder_type' => StockHolds::HOLDER_CART_LINE,
            'holder_id' => 'basket-2',
        ]));
        $this->assertSame('', StockHolds::rememberBindingPolicy(self::STORE, StockHolds::BINDS_ALL, 1));

        $secondRow = \App\Models\Product::withoutGlobalScopes()->find($second);

        $this->assertFalse(
            $service->decrementProductStock($secondRow, 3, false, false, ['store_id' => self::STORE])['applied'],
            'a store that asked for every hold to bind still sold a basket\'s units'
        );
    }

    /**
     * THE PREDICATE HAS ONE SLOT PER HOLDER TYPE, so a fifth type cannot be silently dropped.
     *
     * `applyBindingTo()` pads the `IN` list to `count(HOLDER_TYPES)` to keep the statement's SHAPE
     * constant -- the raw-SQL censuses whitelist a constant string and a policy-dependent `IN`
     * length would be dynamic raw SQL. The cost of that trick is this assertion: a new holder type
     * with no new placeholder would be a hold that SHOULD bind and does not, which sells somebody
     * else's units.
     */
    public function test_the_binding_predicate_has_one_slot_for_every_holder_type(): void
    {
        $sql = (new \ReflectionClass(StockHolds::class))->getConstant('BINDING_SQL');

        $this->assertIsArray($sql);
        $this->assertSame(['product_stock', 'stock'], array_keys($sql), 'a column lost its predicate');

        foreach ($sql as $column => $statement) {
            /* THE `IN` LIST ALONE, not everything after it: the statement carries six further
               placeholders and counting those too would make this assertion pass for any shape,
               which is how a ratchet turns vacuous. */
            $this->assertSame(
                1,
                preg_match('/h\.holder_type IN \(([^)]*)\)/', $statement, $list),
                'the ' . $column . ' predicate has no holder-type IN list at all'
            );
            $this->assertSame(
                count(StockHolds::HOLDER_TYPES),
                substr_count($list[1], '?'),
                'the holder-type IN list of the ' . $column . ' predicate does not have one '
                . 'placeholder per holder type, so a declared type is dropped from the guard'
            );
        }

        /* AND IT IS A CONSTANT, not an interpolated one: the census that classifies raw SQL
           whitelists a constant string joined only by `.`, and anything else is dynamic BY
           DEFAULT. A `sprintf()` here would be reported as a dynamic raw site. */
        foreach ($sql as $statement) {
            $this->assertStringNotContainsString('$', $statement, 'the predicate interpolates');
        }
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
