<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * `INV-003` — THE WRITER AND READER FOR ABSOLUTE STOCK CORRECTIONS.
 * =================================================================================================
 *
 * The lane coordinator's instruction of 2026-12-06, which is this class's whole specification:
 *
 *     "So the buildable half is the audit trail, not the arithmetic. If a merchant cannot answer
 *      'why is this 7 and not 9', the record is not doing its job. Make every path that changes
 *      sellable stock leave a readable row -- including the absolute writes, recorded AS absolute
 *      corrections and distinguishable from movements, so the event log stays honest and nothing
 *      becomes summable by accident."
 *
 * {@see StockMovement} already records every ORDER-path change: four methods on
 * {@see ProductStockService}, every order writer routed through them, and
 * `StockAttributionTest::test_the_uninstrumented_order_writers_are_exactly_these` asserting an
 * EMPTY exception set. What nothing recorded was the other half of the census -- the four files
 * that write the stock columns ABSOLUTELY, measured and declared by
 * `Inv005ReservationPointTest::DECLARED_STOCK_MUTATORS`: the merchant product form, the same form
 * through the admin API the Flutter app calls, and the two catalogue importers. **Zero of the four
 * called `StockMovement::record()`** (measured 2026-12-06: `grep -c StockMovement` answered 0, 0, 0
 * and 1, the 1 being a comment). So a merchant whose figure had been overwritten by a Shopify
 * import had no way at all to find out, and this class is the row that tells them.
 *
 * -------------------------------------------------------------------------------------------------
 *  THREE RULES, EACH ONE LOAD-BEARING
 * -------------------------------------------------------------------------------------------------
 *
 * 1. **IT IS NOT AUTHORITATIVE AND NOTHING READS IT TO DECIDE A SALE.** `products.product_stock`
 *    and `product_variants.stock` remain the only sellable totals; `ProductStockService`'s
 *    conditional `UPDATE ... WHERE product_stock >= ?` remains the only oversell gate. No method
 *    here is called by {@see \App\Support\Commerce\InventoryQuantities}, by `StockHolds`, or by any
 *    availability figure -- asserted by `Inv003StockCorrectionRecordTest`.
 *
 * 2. **IT IS NOT SUMMABLE, STRUCTURALLY.** There is no `direction` column and no `quantity` column
 *    to add up: a row says *"this line went from 9 to 7"*, and a reader who wants the delta
 *    subtracts the pair in front of them. `quantity_before` is NULLABLE because *"there was no
 *    prior figure"* is a real state (a product being created), and writing `0` there would assert
 *    an empty shelf that was never observed -- the inference D-15 forbids.
 *
 * 3. **RECORDING NEVER FAILS THE WRITE IT DESCRIBES.** Same posture as
 *    {@see StockMovement::record()} and for the same measured reason: the stock write has already
 *    happened by the time this is called, so raising here would turn a successful product save into
 *    an error. It logs instead, and the gap shows up as an absent row -- which every reader reports
 *    as *"there is no record"* and never as *"nothing happened"*.
 */
class StockCorrections
{
    /**
     * WHICH DOOR SET THE FIGURE. The safe set, enumerated: anything not in it is refused.
     *
     * CLAUDE.md's rule, which this project has paid for more than once: *when a census hunts for
     * something dangerous, enumerate the SAFE set instead* -- a list of bad spellings is always
     * short by the one nobody thought of. The same applies to a vocabulary: an unknown source is
     * refused here rather than stored, so a new door cannot quietly write rows nobody can read.
     *
     * The four are exactly `Inv005ReservationPointTest::DECLARED_STOCK_MUTATORS` minus
     * `ProductStockService` (which records movements, not corrections), and a fifth absolute writer
     * arriving must add itself here AND to that census.
     */
    public const SOURCE_MERCHANT_FORM = 'merchant_form';
    public const SOURCE_ADMIN_API = 'admin_api';
    public const SOURCE_SHOPIFY_IMPORT = 'shopify_import';
    public const SOURCE_WOOCOMMERCE_IMPORT = 'woocommerce_import';

    /**
     * `INV-003`'s OWN DOOR — THE FIFTH SOURCE, AND THE ONE THE PARAGRAPH ABOVE PREDICTED.
     *
     * The four above are doors that set a figure while doing something else: a merchant editing a
     * product, the same form through the admin API, and two catalogue importers. This one exists to
     * correct the figure and nothing else, which is what makes it the first source whose rows a
     * merchant goes looking for on purpose.
     *
     * **It is NOT a fifth entry in `Inv005ReservationPointTest::DECLARED_STOCK_MUTATORS`, and that
     * is deliberate.** The door writes no column: it calls
     * {@see \App\Services\ProductStockService::applyCountedStock()}, which is already the first
     * declared mutator. A sixth FILE writing these columns would have been a census entry for a
     * write that belongs in an existing one.
     */
    public const SOURCE_STOCKTAKE = 'stocktake';

    public const SOURCES = [
        self::SOURCE_MERCHANT_FORM,
        self::SOURCE_ADMIN_API,
        self::SOURCE_SHOPIFY_IMPORT,
        self::SOURCE_WOOCOMMERCE_IMPORT,
        self::SOURCE_STOCKTAKE,
    ];

    /**
     * WHAT HAPPENED AT THAT DOOR. A create has no prior figure; an update does; a variant row is a
     * different line from its parent product's own column and must not be filed under it.
     */
    public const EVENT_PRODUCT_CREATE = 'product_create';
    public const EVENT_PRODUCT_UPDATE = 'product_update';
    public const EVENT_VARIANT_CREATE = 'variant_create';
    public const EVENT_VARIANT_UPDATE = 'variant_update';

    /**
     * `INV-003` — A STOCKTAKE: the merchant counted the shelf and this is what was there.
     *
     * Its own event rather than a reuse of `product_update`, because the two make different claims:
     * `product_update` says *"a figure was typed while a product was being edited"* and this says
     * *"the shelf was counted"*. A merchant reading their own history acts differently on each, and
     * a history that cannot tell them apart answers *"why is this 7 and not 9"* with *"somebody
     * typed 7"*.
     */
    public const EVENT_STOCKTAKE_COUNT = 'stocktake_count';

    /**
     * `INV-003` — AN ADJUSTMENT, AND **WHY**. Five events rather than one plus a `reason` column.
     *
     * **A NEW COLUMN WAS THE OBVIOUS ALTERNATIVE AND IS REFUSED ON THIS TABLE'S OWN TERMS.** The
     * `event` column already means *"what happened at that door"* -- the docblock above says so --
     * and a reason for an adjustment is exactly that. Adding a column would mean a migration, a
     * change to the measured DDL in {@see \App\Support\Database\StockCorrectionSchema} and a new
     * `information_schema` expectation in the MySQL harness, all to carry a word the existing
     * vocabulary can carry. And the vocabulary is already default-denial: an unknown word is
     * refused rather than coerced into a neighbouring one, which a free-text column would not be.
     *
     * **`other` IS IN THE LIST ON PURPOSE.** The alternative is a merchant filing a real
     * write-off under `damaged` because the form offered nothing else, which puts a wrong fact in
     * the record rather than an unspecific one. The note carries their own words beside it.
     */
    public const EVENT_ADJUSTMENT_DAMAGED = 'adjustment_damaged';
    public const EVENT_ADJUSTMENT_LOST = 'adjustment_lost';
    public const EVENT_ADJUSTMENT_FOUND = 'adjustment_found';
    public const EVENT_ADJUSTMENT_RETURNED = 'adjustment_returned';
    public const EVENT_ADJUSTMENT_OTHER = 'adjustment_other';

    /**
     * THE FIVE A MERCHANT MAY CHOOSE AT THE ADJUSTMENT DOOR, which is NARROWER than {@see EVENTS}
     * for the same reason `StockHolds::MERCHANT_HOLDER_TYPES` is narrower than its own full list:
     * the service's vocabulary serves every writer, and the narrowing is a property of one door.
     * A merchant must not be able to file an adjustment as `product_update` and make their own edit
     * look like the product form's.
     */
    public const ADJUSTMENT_EVENTS = [
        self::EVENT_ADJUSTMENT_DAMAGED,
        self::EVENT_ADJUSTMENT_LOST,
        self::EVENT_ADJUSTMENT_FOUND,
        self::EVENT_ADJUSTMENT_RETURNED,
        self::EVENT_ADJUSTMENT_OTHER,
    ];

    public const EVENTS = [
        self::EVENT_PRODUCT_CREATE,
        self::EVENT_PRODUCT_UPDATE,
        self::EVENT_VARIANT_CREATE,
        self::EVENT_VARIANT_UPDATE,
        self::EVENT_STOCKTAKE_COUNT,
        self::EVENT_ADJUSTMENT_DAMAGED,
        self::EVENT_ADJUSTMENT_LOST,
        self::EVENT_ADJUSTMENT_FOUND,
        self::EVENT_ADJUSTMENT_RETURNED,
        self::EVENT_ADJUSTMENT_OTHER,
    ];

    /** No variant: the product's own `product_stock` column. Mirrors `StockHolds::NO_VARIANT`. */
    public const NO_VARIANT = 0;

    private const TABLE = 'stock_corrections';

    /**
     * Is the record installed at all?
     *
     * The migration is development-and-test only, so in production the table does not exist. A
     * caller that treated a missing table as *"no correction was ever made"* would be making
     * exactly the inference D-15 forbids, so every reader here returns an EMPTY result and the
     * screen says *"no history is available"* rather than *"nothing has changed"*.
     */
    public static function available(): bool
    {
        try {
            return Schema::hasTable(self::TABLE);
        } catch (\Throwable $theSchemaIsUnreadable) {
            return false;
        }
    }

    /**
     * Record one absolute correction. Never throws, never blocks the write it describes.
     *
     * @param  array<string, mixed>  $correction  store_id, product_id, quantity_after required;
     *                                            variant_id, quantity_before, source, event,
     *                                            actor_id, note optional
     */
    public static function record(array $correction): void
    {
        if (! self::available()) {
            return;
        }

        $storeId = $correction['store_id'] ?? null;
        $productId = $correction['product_id'] ?? null;

        if (! is_numeric($storeId) || (int) $storeId <= 0) {
            /* No tenant, no row. A correction we cannot attribute to a store is not evidence, and
               writing it would put one tenant's row where another's query might read it. */
            Log::warning('INV-003: stock correction not recorded: no store', ['correction' => $correction]);

            return;
        }

        if (! is_numeric($productId) || (int) $productId <= 0) {
            Log::warning('INV-003: stock correction not recorded: no product', ['correction' => $correction]);

            return;
        }

        if (! array_key_exists('quantity_after', $correction) || ! is_numeric($correction['quantity_after'])) {
            /*
             * THE FIGURE AFTER IS THE STATEMENT THE ROW EXISTS TO MAKE. A row without it is a
             * timestamp with nothing in it, and a history full of those is worse than an empty one
             * because the merchant will scroll through it believing it says something.
             */
            Log::warning('INV-003: stock correction not recorded: no resulting figure', ['correction' => $correction]);

            return;
        }

        $source = (string) ($correction['source'] ?? '');
        $event = (string) ($correction['event'] ?? '');

        if (! in_array($source, self::SOURCES, true) || ! in_array($event, self::EVENTS, true)) {
            /* DEFAULT DENIAL on the vocabulary: an unknown word is refused, not coerced into a
               neighbouring one. A coerced word reads as a fact on the merchant's screen. */
            Log::warning('INV-003: stock correction not recorded: unknown source or event', [
                'source' => $source,
                'event' => $event,
            ]);

            return;
        }

        $variantId = $correction['variant_id'] ?? null;

        try {
            DB::table(self::TABLE)->insert([
                'store_id' => (int) $storeId,
                'product_id' => (int) $productId,
                'variant_id' => is_numeric($variantId) && (int) $variantId > 0 ? (int) $variantId : null,
                /* NULL stays NULL: "no prior figure was observed" is not the same claim as 0. */
                'quantity_before' => isset($correction['quantity_before']) && is_numeric($correction['quantity_before'])
                    ? (int) $correction['quantity_before']
                    : null,
                'quantity_after' => (int) $correction['quantity_after'],
                'source' => $source,
                'event' => $event,
                'actor_id' => isset($correction['actor_id']) && is_numeric($correction['actor_id'])
                    && (int) $correction['actor_id'] > 0 ? (int) $correction['actor_id'] : null,
                /*
                 * `mb_substr`, NOT `substr`, AND WHAT THE DIFFERENCE COSTS DEPENDS ON ONE CONFIG
                 * FLAG -- MEASURED BOTH WAYS ON MariaDB 10.11.14 ON 2026-12-06, because the first
                 * version of this comment asserted only the worse half and was wrong about which
                 * half this product gets.
                 *
                 * `note` is `varchar(191)`, which MySQL counts in CHARACTERS. `substr()` counts
                 * BYTES, so an Arabic note -- two bytes a letter in UTF-8 -- is cut in the middle
                 * of a letter. Then:
                 *
                 *   - with strict mode, as a server ships it, `utf8mb4` REFUSES the insert
                 *     (`1366 Incorrect string value: '\xD9'`). The insert below is inside a `try`,
                 *     so the whole correction is swallowed into a log line and the merchant's
                 *     history silently misses the edit.
                 *   - with this application's own connection -- `'strict' => false` in
                 *     `config/database.php` -- the insert is ACCEPTED and the value stored MANGLED:
                 *     191 bytes, 96 characters, the broken letter replaced by `?`. **95 of the
                 *     merchant's 191 letters are gone and nothing is said.**
                 *
                 * **SQLITE CANNOT SEE EITHER**: it has no character set to violate and no length
                 * limit to hit, so the suite passes whichever function is used. The one instrument
                 * is `verify-inv003-stock-corrections-on-mysql.php` §F, which keeps the
                 * byte-truncated shape as a permanent control, asserts the invariant that holds in
                 * both worlds, and PRINTS which of the two the connection gave.
                 */
                'note' => isset($correction['note']) && trim((string) $correction['note']) !== ''
                    ? mb_substr((string) $correction['note'], 0, 191) : null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        } catch (\Throwable $theRecordCouldNotBeWritten) {
            Log::warning('INV-003: stock correction not recorded', [
                'reason' => $theRecordCouldNotBeWritten->getMessage(),
                'correction' => $correction,
            ]);
        }
    }

    /**
     * RECORD A PRODUCT'S OWN FIGURE, from a model the calling door already holds.
     *
     * The convenience exists so that ten legacy call sites in two 4,000-line controllers are one
     * line each rather than eight, and so that the knowledge of WHERE each field comes from lives
     * here instead of in ten copies -- CLAUDE.md's rule about a second copy of a walk being *wrong
     * AND passing* applies to a second copy of a field mapping just as well.
     *
     * **`$before` IS THE CALLER'S TO SUPPLY AND MUST BE READ BEFORE THE SAVE.** `Model::save()`
     * calls `syncOriginal()`, so `getOriginal()` AFTER a save returns the NEW value and a helper
     * that read it here would record `7 -> 7` on every edit. Measured in exactly that shape while
     * writing this: the pair has to be captured at the assignment, which is why the call sites read
     * `$ssBefore = $product->getOriginal('product_stock')` on the line above their save.
     *
     * **THE ACTOR COMES FROM THE DEFAULT (`web`) GUARD, WHICH IS CORRECT FOR ALL FOUR DOORS AND
     * WOULD NOT BE FOR A STOREFRONT ONE.** CLAUDE.md records that `auth()->user()` reads the `web`
     * guard and is null for a shopper; every source in {@see SOURCES} is a merchant panel door or
     * the admin API, whose `custom.auth` logs a `User` into `web`. A NULL here therefore means *"no
     * panel session was observed"* -- an import run from a console command -- and never *"a shopper
     * did it"*.
     */
    public static function noteProductFigure(
        $product,
        string $source,
        string $event,
        $before = null,
        ?string $note = null
    ): void {
        if (! is_object($product)) {
            return;
        }

        self::record([
            'store_id' => $product->store_id ?? null,
            'product_id' => $product->id ?? null,
            'variant_id' => null,
            'quantity_before' => $before,
            'quantity_after' => $product->product_stock ?? null,
            'source' => $source,
            'event' => $event,
            'actor_id' => self::actorId(),
            'note' => $note,
        ]);
    }

    /**
     * RECORD A VARIANT'S OWN FIGURE. The store comes from the PARENT PRODUCT, deliberately.
     *
     * `product_variants.store_id` is `->nullable()` and the merchant product form is the only writer
     * that fills it, so a legacy or imported variant row can carry NULL -- and a correction filed
     * under store NULL is refused by {@see record()} and lost. The lane coordinator's instruction of
     * 2026-12-06 settled the same question for `INV-002`'s figures in these words: *"confine through
     * the parent product, which is both the safer predicate and the one your own holds path already
     * uses"*. This is that decision applied to the record rather than to the predicate, and the
     * caller passes the product it already has in scope so no second read is introduced.
     */
    public static function noteVariantFigure(
        $variant,
        $product,
        string $source,
        string $event,
        $before = null,
        ?string $note = null
    ): void {
        if (! is_object($variant) || ! is_object($product)) {
            return;
        }

        self::record([
            'store_id' => $product->store_id ?? null,
            'product_id' => $product->id ?? null,
            'variant_id' => $variant->id ?? null,
            'quantity_before' => $before,
            'quantity_after' => $variant->stock ?? null,
            'source' => $source,
            'event' => $event,
            'actor_id' => self::actorId(),
            'note' => $note,
        ]);
    }

    /** The panel user, or null. See {@see noteProductFigure()} for why the default guard is right. */
    private static function actorId(): ?int
    {
        try {
            $id = auth()->id();

            return is_numeric($id) && (int) $id > 0 ? (int) $id : null;
        } catch (\Throwable $thereIsNoResolvableGuard) {
            return null;
        }
    }

    /**
     * One line's corrections, newest first.
     *
     * `$variantId` of {@see NO_VARIANT} means the product's own column, and that is a DIFFERENT
     * line from any of its variants -- the same separation `InventoryQuantities` keeps, and for the
     * same reason: the two figures live in two columns and do not come to each other.
     *
     * @return \Illuminate\Support\Collection<int, object>
     */
    public static function forLine($storeId, $productId, $variantId = self::NO_VARIANT, int $limit = 20)
    {
        if (! self::available() || ! is_numeric($storeId) || ! is_numeric($productId)) {
            return collect();
        }

        $query = DB::table(self::TABLE)
            ->where('store_id', (int) $storeId)
            ->where('product_id', (int) $productId);

        if (is_numeric($variantId) && (int) $variantId > 0) {
            $query->where('variant_id', (int) $variantId);
        } else {
            $query->whereNull('variant_id');
        }

        return $query->orderByDesc('id')->limit(max(1, $limit))->get();
    }

    /**
     * Every correction for one product AND all of its variants, newest first.
     *
     * One query rather than one per variant: the history screen asks about a whole product, and a
     * query per variant would be a query per row on a matrix with fifty of them.
     *
     * @return \Illuminate\Support\Collection<int, object>
     */
    public static function forProduct($storeId, $productId, int $limit = 50)
    {
        if (! self::available() || ! is_numeric($storeId) || ! is_numeric($productId)) {
            return collect();
        }

        return DB::table(self::TABLE)
            ->where('store_id', (int) $storeId)
            ->where('product_id', (int) $productId)
            ->orderByDesc('id')
            ->limit(max(1, $limit))
            ->get();
    }
}
