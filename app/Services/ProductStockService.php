<?php

namespace App\Services;

use App\Models\Product;
use App\Models\ProductVariant;
use App\Support\Commerce\InventoryQuantities;
use Illuminate\Support\Facades\Log;

/**
 * Atomic stock decrement for the order path.
 *
 * WHY THIS EXISTS
 * ---------------
 * Every order writer decremented stock by reading the row, subtracting in PHP
 * and saving it back:
 *
 *     $remain_stock = $Product->product_stock - $qtyy;
 *     $Product->product_stock = $remain_stock;
 *     $Product->save();
 *
 * That is a lost update. Two checkouts that read the same stock both write
 * `stock - qty` and the second overwrites the first, so the shop oversells by
 * exactly the quantity of the orders it processed concurrently. And because
 * `products.product_stock` is a SIGNED integer and the cart quantity is taken
 * raw, the subtraction also goes NEGATIVE — for which no concurrency is even
 * required.
 *
 * The pattern was written out five times across PaymentController and
 * PaymentService. It now lives here once and those five sites call it; this
 * REPLACES the duplication rather than sitting beside it.
 *
 * WHY NO LOCK
 * -----------
 * A single conditional UPDATE is atomic in the database by itself:
 *
 *     UPDATE products SET product_stock = product_stock - ?
 *      WHERE id = ? AND product_stock >= ?
 *
 * The row lock is taken and released by that statement, and "zero rows
 * affected" is the authoritative answer that stock was insufficient. A
 * SELECT ... FOR UPDATE plus a second statement would be strictly more code
 * holding a lock for strictly longer, to no benefit.
 *
 * BACKORDERS ARE PRESERVED — AND THE SENTENCE "OR NO VALUE AT ALL" IS NO LONGER TRUE, BY THE
 * OWNER'S `J74` RULING OF 2026-12-02
 * ------------------------
 * This paragraph read: *"The availability guard is only applied when the product forbids ordering
 * below stock — `stock_order_status === 'not_allow'`, the same test App\Models\Cart and
 * ApiController already use. A product configured for backorder ('notify_customer', or no value at
 * all) still decrements, and may still go negative, exactly as before: tightening that would
 * silently remove the backorder feature, which is a merchant-facing behaviour and not this fix's
 * business."*
 *
 * The clause in parentheses is what moved. `J74` is *"Overselling must require explicit
 * permission"*, so **"no value at all" is no longer a backorder configuration**: a row carrying
 * NULL, the integer `0`, `''` on a stock-tracked product or an unrecognised word now REFUSES. The
 * rest of the paragraph stands verbatim and is the reason the two explicit permissions
 * (`notify_customer`, `allow`) are untouched — tightening THOSE away would remove the merchant-
 * facing feature, and they still decrement and may still go negative.
 *
 * The whole decision, its four answers and the compatibility clause for products that do not count
 * stock at all live in {@see \App\Support\Commerce\BackorderPolicy::permitsOversell()}, which
 * {@see mustNotOversell()} simply asks.
 */
class ProductStockService
{
    /** The decrement was applied. */
    public const APPLIED = 'applied';

    /** Stock was insufficient and the product forbids ordering below it. */
    public const INSUFFICIENT = 'insufficient_stock';

    /** There was nothing to decrement (no quantity, or no row). */
    public const SKIPPED = 'skipped';

    /**
     * The decrement was applied even though stock was short, because the caller
     * had passed the point where refusing is possible -- see $allowOversell.
     */
    public const OVERSOLD = 'applied_oversold';

    /**
     * `INV-002`, 2026-12-06: THE UNITS ARE ON THE SHELF AND THEY ARE PROMISED TO SOMEBODY ELSE.
     *
     * A DIFFERENT FACT FROM {@see INSUFFICIENT} AND THE SHOPPER MUST NOT BE TOLD THE OTHER ONE.
     * The coordinator's ruling of 2026-12-06 states the condition in those terms -- *"a unit held
     * for someone else is not 'out of stock'"* -- so the refusal carries its own reason rather than
     * borrowing the one that means the shelf is empty. `SaleAvailability::HELD_FOR_OTHERS` is the
     * shopper-facing wording for the same fact, in both languages, and
     * `InventoryQuantities::forProduct()`'s `over_committed` is the merchant-facing one.
     *
     * It is DERIVED AND NEVER GUESSED: {@see classifyRefusal()} re-reads the row only after the
     * atomic `UPDATE` has already refused, so the classification cannot change what the gate did.
     */
    public const HELD_FOR_OTHERS = 'held_for_other_orders';

    /* INV-003 (lane p-b-inv003) stocktake outcomes. */
    public const FIGURE_MOVED = 'figure_moved';
    public const UNCHANGED = 'unchanged';

    /**
     * DID THE GATE REFUSE THE SALE? — ask this, never `=== INSUFFICIENT`.
     *
     * **THIS METHOD EXISTS BECAUSE ADDING {@see HELD_FOR_OTHERS} WOULD OTHERWISE HAVE BEEN A
     * SILENT FREE ORDER, AND THE FIRST DRAFT OF THAT CHANGE WAS.** Two callers --
     * `AppliesCartStockChanges::decrementStockOrFail()` and `PaymentService`'s copy -- discriminated
     * on ONE reason:
     *
     *     if ($result['reason'] !== ProductStockService::INSUFFICIENT) {
     *         // Nothing to decrement (no quantity, or no row). ... carrying on matches the old
     *         // behaviour exactly.
     *         return null;
     *     }
     *
     * A new refusal reason therefore took the *carry on* exit: the hold would have refused the
     * decrement, the comment would have read it as "nothing to decrement", and **the order would
     * have been placed with the units never taken off the shelf** -- strictly worse than
     * overselling, because the shop then ships goods it still counts as in stock. The comment
     * asserted the opposite of what the branch did, which is how such a thing survives a review.
     *
     * SO THE SAFE SET IS ENUMERATED AND EVERYTHING ELSE IS A REFUSAL BY DEFAULT. Three reasons mean
     * *do not abandon anything*: {@see APPLIED} and {@see OVERSOLD} took the stock, and
     * {@see SKIPPED} means there was nothing to take. Any OTHER reason -- including one added after
     * this sentence -- is a refusal, so the next one cannot acquire the wrong exit by being
     * forgotten. `CLAUDE.md` §3 records that a list of dangerous spellings is always short by the
     * one nobody thought of; this is the same rule applied to a reason code.
     */
    public static function refusedTheSale(mixed $reason): bool
    {
        return ! in_array($reason, [self::APPLIED, self::OVERSOLD, self::SKIPPED], true);
    }

    /**
     * Decrement a product's own stock.
     *
     * @param  \App\Models\Product $product A loaded Product. Its in-memory
     *                                      `product_stock` is refreshed to the
     *                                      post-decrement value so the caller's
     *                                      low-stock and out-of-stock checks
     *                                      read the real figure.
     * @param  mixed $qty
     * @param  bool  $requireAvailability See {@see decrementVariantStock()}; the
     *                                    manual-admin writer needs it.
     * @return array{applied: bool, reason: string, quantity: int, remaining: ?int}
     */
    public function decrementProductStock(
        $product,
        $qty,
        bool $allowOversell = false,
        bool $requireAvailability = false,
        array $evidence = []
    ): array {
        $quantity = $this->normaliseQuantity($qty);

        if ($product === null || empty($product->id) || $quantity === null) {
            return $this->result(false, self::SKIPPED, 0, null);
        }

        $query = Product::query()->whereKey($product->id);

        // $allowOversell is set ONLY by a caller that has already passed the point
        // where refusing is possible -- a post-capture order writer. Dropping the
        // guard there restores the exact pre-existing unguarded decrement rather
        // than abandoning an order whose money is already taken. The atomic
        // conditional UPDATE is still the only write; only its predicate changes.
        $bound = false;

        if (($this->mustNotOversell($product) || $requireAvailability) && !$allowOversell) {
            $query->where('product_stock', '>=', $quantity);

            /*
             * `INV-002`, 2026-12-06 -- THE HOLD BINDS, AND IT BINDS INSIDE THIS SAME `if`.
             *
             * Two decisions are packed into that placement and both are deliberate:
             *
             *   1. **A PRODUCT THAT EXPLICITLY PERMITS OVERSELLING IS NOT MADE STRICTER BY A HOLD.**
             *      The guard above is skipped for such a row because its merchant has said selling
             *      past zero is acceptable, and `StockHolds::place()` lets the same row be HELD past
             *      zero for the same reason. A hold that refused it would be a SECOND oversell
             *      vocabulary for one column, which `ARCH-002` forbids and which `J74` settled.
             *   2. **`$allowOversell` IS STILL ABSOLUTE.** That flag is set only by a caller past
             *      the point where refusing is possible -- a post-capture order writer. A hold must
             *      never abandon an order whose money is already taken; the merchant resolves that
             *      from the stock screen, which is a figure being pessimistic rather than a payment
             *      being lost.
             *
             * The predicate goes INSIDE the write, as a subquery on the statement that was already
             * running: see `StockHolds::BINDING_SQL` for the measurement that rules out a
             * read-then-compare guard and the `lockForUpdate()` in front of it, which measured
             * WORSE than no guard at all on this project's own MariaDB.
             */
            $bound = StockHolds::applyBindingTo(
                $query,
                'product_stock',
                $product->store_id ?? null,
                $product->id,
                $quantity,
                StockHolds::NO_VARIANT,
                $evidence['hold_holder_type'] ?? null,
                $evidence['hold_holder_id'] ?? null
            );
        }

        $affected = $query->decrement('product_stock', $quantity);

        if ($affected === 0) {
            $refusal = $this->classifyRefusal(
                $bound,
                Product::class,
                $product->id,
                'product_stock',
                $quantity,
                $product->store_id ?? null,
                (int) $product->id,
                StockHolds::NO_VARIANT,
                $evidence
            );

            /* E13: A REFUSAL IS EVIDENCE TOO, and the most important kind. "The order tried and
               failed" is a different fact from "the order took stock", and a replacement built on
               the second while the first is true deducts stock twice. `applied => false`. */
            $this->recordMovement($evidence, [
                'product_id' => $product->id,
                'direction' => \App\Services\StockMovement::OUT,
                'quantity' => $quantity,
                'applied' => false,
                'outcome' => $refusal,
            ]);

            return $this->result(false, $refusal, $quantity, null);
        }

        $remaining = $this->refreshStock($product, Product::class, 'product_stock');

        /* INV-001 / INV-007 — record WHICH WAREHOUSE the units came off, for a store that has
           said. Placed here rather than in each of the two success arms below so the oversold
           path inherits it: the goods really left in that case too. A no-op for every store on
           the platform as it stands, and it cannot change the figure above or the array returned
           below -- see sourceFromWarehouse(). */
        $this->sourceFromWarehouse($product, false, $quantity, $evidence);

        /* INV-002 — THE SALE IS THE EVENT THAT ENDS A HOLD. See releaseConsumedHolds(). */
        $this->releaseConsumedHolds($evidence, (int) $product->id, StockHolds::NO_VARIANT);

        // A negative remainder on a product that forbids overselling means the
        // guard was deliberately bypassed and the shop is now oversold. That is a
        // real operational exception for the merchant to resolve, so it is reported
        // at critical -- but it is NOT an error for the shopper, whose payment
        // succeeded.
        if ($allowOversell && $this->mustNotOversell($product) && $remaining !== null && $remaining < 0) {
            Log::critical('Stock decremented below zero on an order path that cannot refuse', [
                'model' => Product::class,
                'id' => $product->id,
                'requested_quantity' => $quantity,
                'remaining_stock' => $remaining,
            ]);

            $this->recordMovement($evidence, [
                'product_id' => $product->id,
                'direction' => \App\Services\StockMovement::OUT,
                'quantity' => $quantity,
                'applied' => true,
                'outcome' => self::OVERSOLD,
            ]);

            return $this->result(true, self::OVERSOLD, $quantity, $remaining);
        }

        $this->recordMovement($evidence, [
            'product_id' => $product->id,
            'direction' => \App\Services\StockMovement::OUT,
            'quantity' => $quantity,
            'applied' => true,
            'outcome' => self::APPLIED,
        ]);

        return $this->result(true, self::APPLIED, $quantity, $remaining);
    }

    /**
     * Decrement a product variant's stock.
     *
     * @param  \App\Models\ProductVariant $variant A loaded variant. Its
     *                                             in-memory `stock` is refreshed.
     * @param  mixed $qty
     * @param  bool  $requireAvailability Apply the `>=` predicate even when the
     *        row permits a backorder.
     *
     *        WHY THIS EXISTS, and why it is not the default. The two storefront
     *        writers must honour `stock_order_status` because a backorder is a
     *        merchant-facing feature there. OrderController::store() is
     *        different: it is the MANUAL merchant-admin writer, and its original
     *        code refused the line whenever `stock < qty` with no reference to
     *        `stock_order_status` at all (`if ($variant->stock < $qty) throw`).
     *        Making the service the only guard there would therefore have
     *        LOOSENED that writer -- a manual order for a backorder-enabled
     *        product would newly be accepted -- which is a behaviour change, not
     *        a fix. This flag lets that writer keep its own stricter rule while
     *        still getting the atomic conditional UPDATE.
     *
     *        It defaults to false, so every pre-existing call site
     *        (PaymentController:118-119/155-156, PaymentService:126-127/163-164)
     *        is unchanged.
     * @return array{applied: bool, reason: string, quantity: int, remaining: ?int}
     */
    public function decrementVariantStock(
        $variant,
        $qty,
        bool $allowOversell = false,
        bool $requireAvailability = false,
        array $evidence = []
    ): array {
        $quantity = $this->normaliseQuantity($qty);

        if ($variant === null || empty($variant->id) || $quantity === null) {
            return $this->result(false, self::SKIPPED, 0, null);
        }

        $query = ProductVariant::query()->whereKey($variant->id);

        // $allowOversell is set ONLY by a caller that has already passed the point
        // where refusing is possible -- a post-capture order writer. Dropping the
        // guard there restores the exact pre-existing unguarded decrement rather
        // than abandoning an order whose money is already taken. The atomic
        // conditional UPDATE is still the only write; only its predicate changes.
        $bound = false;

        if (($this->mustNotOversell($variant) || $requireAvailability) && !$allowOversell) {
            $query->where('stock', '>=', $quantity);

            /* `INV-002`, 2026-12-06 -- the hold binds. The two decisions packed into this
               placement are set out in decrementProductStock(); they are the same here.

               **THE STORE COMES FROM THE PARENT PRODUCT AND NEVER FROM `product_variants.store_id`,
               WHICH IS NULLABLE.** `StockHolds::storeForProduct()` is the one place that rule is
               implemented, and a NULL read as a tenant key is what made a variant's own reserved
               figure answer 0 before 2026-12-06. */
            $bound = StockHolds::applyBindingTo(
                $query,
                'stock',
                StockHolds::storeForProduct($variant->product_id ?? null),
                $variant->product_id ?? null,
                $quantity,
                $variant->id,
                $evidence['hold_holder_type'] ?? null,
                $evidence['hold_holder_id'] ?? null
            );
        }

        $affected = $query->decrement('stock', $quantity);

        if ($affected === 0) {
            $refusal = $this->classifyRefusal(
                $bound,
                ProductVariant::class,
                $variant->id,
                'stock',
                $quantity,
                StockHolds::storeForProduct($variant->product_id ?? null),
                (int) ($variant->product_id ?? 0),
                (int) $variant->id,
                $evidence
            );

            /* E13: A REFUSAL IS EVIDENCE TOO, and the most important kind. "The order tried and
               failed" is a different fact from "the order took stock", and a replacement built on
               the second while the first is true deducts stock twice. `applied => false`. */
            $this->recordMovement($evidence, [
                'variant_id' => $variant->id,
                'direction' => \App\Services\StockMovement::OUT,
                'quantity' => $quantity,
                'applied' => false,
                'outcome' => $refusal,
            ]);

            return $this->result(false, $refusal, $quantity, null);
        }

        $remaining = $this->refreshStock($variant, ProductVariant::class, 'stock');

        /* INV-001 / INV-007 — see the matching call in decrementProductStock(). */
        $this->sourceFromWarehouse($variant, true, $quantity, $evidence);

        /* INV-002 — see the matching call in decrementProductStock(). */
        $this->releaseConsumedHolds(
            $evidence,
            (int) ($variant->product_id ?? 0),
            (int) $variant->id
        );

        // A negative remainder on a product that forbids overselling means the
        // guard was deliberately bypassed and the shop is now oversold. That is a
        // real operational exception for the merchant to resolve, so it is reported
        // at critical -- but it is NOT an error for the shopper, whose payment
        // succeeded.
        if ($allowOversell && $this->mustNotOversell($variant) && $remaining !== null && $remaining < 0) {
            Log::critical('Stock decremented below zero on an order path that cannot refuse', [
                'model' => ProductVariant::class,
                'id' => $variant->id,
                'requested_quantity' => $quantity,
                'remaining_stock' => $remaining,
            ]);

            $this->recordMovement($evidence, [
                'variant_id' => $variant->id,
                'direction' => \App\Services\StockMovement::OUT,
                'quantity' => $quantity,
                'applied' => true,
                'outcome' => self::OVERSOLD,
            ]);

            return $this->result(true, self::OVERSOLD, $quantity, $remaining);
        }

        $this->recordMovement($evidence, [
            'variant_id' => $variant->id,
            'direction' => \App\Services\StockMovement::OUT,
            'quantity' => $quantity,
            'applied' => true,
            'outcome' => self::APPLIED,
        ]);

        return $this->result(true, self::APPLIED, $quantity, $remaining);
    }

    /**
     * Give stock back.
     *
     * Used to compensate an applied decrement when the order it was taken for
     * could not be written, so a failed checkout does not silently consume
     * inventory. This is a correction of this service's own effect, not a
     * general stock-adjustment API.
     */
    public function restoreProductStock($productId, int $quantity, array $evidence = []): void
    {
        if (empty($productId) || $quantity <= 0) {
            return;
        }

        $affected = Product::query()->whereKey($productId)->increment('product_stock', $quantity);
        $this->flushModelCache(Product::class);

        /* `applied` is the AFFECTED ROW COUNT, not the fact that we called increment(). A restore
           for a product that no longer exists changes nothing, and recording it as applied would
           make `movedOutFor()` believe stock came back when it did not. */
        $this->recordMovement($evidence, [
            'product_id' => $productId,
            'direction' => \App\Services\StockMovement::IN,
            'quantity' => $quantity,
            'applied' => $affected > 0,
            'outcome' => $affected > 0 ? self::APPLIED : self::SKIPPED,
        ]);
    }

    /** Give variant stock back. See {@see restoreProductStock()}. */
    public function restoreVariantStock($variantId, int $quantity, array $evidence = []): void
    {
        if (empty($variantId) || $quantity <= 0) {
            return;
        }

        $affected = ProductVariant::query()->whereKey($variantId)->increment('stock', $quantity);
        $this->flushModelCache(ProductVariant::class);

        /* See restoreProductStock(): `applied` is the affected row count. */
        $this->recordMovement($evidence, [
            'variant_id' => $variantId,
            'direction' => \App\Services\StockMovement::IN,
            'quantity' => $quantity,
            'applied' => $affected > 0,
            'outcome' => $affected > 0 ? self::APPLIED : self::SKIPPED,
        ]);
    }

    /**
     * `INV-002` — UNITS FREE TO COMMIT: `max(0, recorded − held)`, from the one place that computes it.
     *
     * The service's own door onto the figure, so a caller that already holds this object does not
     * have to know which projection owns the arithmetic. It delegates and adds nothing:
     * {@see \App\Support\Commerce\InventoryQuantities::forProduct()} is the single source and a
     * second computation here would be the double-count a reservation ledger fails by.
     *
     * **IT IS NOT THE SALE GATE AND MUST NOT BECOME ONE.** The gate is the conditional
     * `UPDATE ... WHERE product_stock >= ?` in the two decrement methods above, which reads the
     * column alone — so a hold can never fail a checkout that is already under way. What this
     * answers is what the merchant may promise to somebody ELSE.
     */
    public function freeToCommit(mixed $storeId, mixed $productId, mixed $variantId = StockHolds::NO_VARIANT): int
    {
        $store = filter_var($storeId, FILTER_VALIDATE_INT);
        $product = filter_var($productId, FILTER_VALIDATE_INT);

        if ($store === false || $store < 1 || $product === false || $product < 1) {
            return 0;
        }

        return (int) InventoryQuantities::forProduct(
            $store,
            $product,
            (int) (filter_var($variantId, FILTER_VALIDATE_INT) ?: StockHolds::NO_VARIANT)
        )['available'];
    }

    /**
     * `INV-002` — PLACE OR EXTEND A HOLD. Returns `''` on success, else a {@see StockHolds} reason.
     *
     * The ledger's writes go through {@see StockHolds::place()}, which owns the availability check,
     * the idempotence and the row lock; this is the door, so that a caller holding this service does
     * not acquire a second way in. It adds no rule of its own — a second availability rule here
     * would be the second vocabulary `ARCH-002` forbids.
     */
    public function hold(array $hold): string
    {
        return StockHolds::place($hold);
    }

    /** `INV-002` — release every live hold for one justification. See {@see StockHolds::release()}. */
    public function releaseHold(mixed $storeId, mixed $holderType, mixed $holderId, ?string $lineKey = null): int
    {
        return StockHolds::release($storeId, $holderType, $holderId, $lineKey);
    }

    /**
     * `INV-002` — THE SALE HAS TAKEN THE UNITS, SO THE HOLD THAT PROMISED THEM IS OVER.
     *
     * **A NO-OP FOR EVERY CALLER THAT HOLDS NOTHING**, which is every caller on the platform as it
     * stands: it reads `hold_holder_type` / `hold_holder_id` out of the evidence array and returns 0
     * when they are absent. So this is additive in the strict sense and no existing stock path
     * changes behaviour — asserted by `StockHoldLedgerTest`, not assumed.
     *
     * WHY IT MATTERS THE MOMENT A HOLD EXISTS: the units have now left the column, so a hold that
     * survived the sale would subtract them a SECOND time and the shop would stop selling stock it
     * physically has. Double-counting is the hazard a reservation ledger actually fails by, and the
     * sale is the event that ends the hold.
     *
     * POSITIONED PAST THE `$affected === 0` RETURN in both callers, like the warehouse sourcing
     * beside it: a REFUSED decrement must leave the hold alone, because the units were never taken
     * and whoever was promised them still is.
     *
     * It cannot change the figure this service returns, the oversell decision or the movement
     * record — it runs after all three and returns nothing to either caller.
     */
    private function releaseConsumedHolds(array $evidence, int $productId, int $variantId): void
    {
        if ($productId < 1) {
            return;
        }

        try {
            StockHolds::releaseConsumed($evidence, $productId, $variantId);
        } catch (\Throwable $theLedgerIsUnreadable) {
            \App\Support\Database\RetriedTransaction::rethrowIfLost($theLedgerIsUnreadable);
            /* ADVISORY, for the reason `flushModelCache()` beside it is: the stock write has already
               happened, so raising here would turn a successful order into an error after money may
               have been taken -- the F121/F123 shape this project has been bitten by twice. Worst
               case a hold outlives the sale it was for and the merchant releases it by hand from the
               screen, which is a figure being pessimistic rather than a sale being lost. */
            Log::warning('INV-002: a consumed stock hold could not be released', [
                'product_id' => $productId,
                'variant_id' => $variantId,
                'error' => $theLedgerIsUnreadable->getMessage(),
            ]);
        }
    }

    /**
     * `INV-003` — A STOCKTAKE OR AN ADJUSTMENT: MOVE THE RECORDED FIGURE TO WHAT WAS COUNTED.
     *
     * **THIS IS THE ARITHMETIC `INV-003` ASKS FOR, AND IT LIVES HERE RATHER THAN IN THE DOOR FOR
     * THREE MEASURED REASONS.** The plan's *"stocktakes and adjustments"* names a path that moves
     * `products.product_stock` by a merchant-entered count, and until now no such path existed:
     * what shipped was the RECORD of the absolute writes the product form and the importers already
     * made. A door writing the column itself would have been the obvious place to put it and would
     * have been wrong three times over:
     *
     *   1. **`refreshStock()` FLUSHES THE MODEL CACHE AND A DOOR WOULD NOT.** CLAUDE.md records the
     *      measurement: `Model::query()->decrement()` invalidates (the caching package's
     *      `CachedBuilder` acts on its own write methods) while `DB::table()->decrement()` leaves
     *      every later Eloquent read, route-model binding included, serving the PRE-WRITE row. A
     *      stocktake written raw and read back through Eloquent reads clean for the wrong reason,
     *      and under `CACHE_STORE=array` it reads clean for the rest of the test.
     *   2. **`ARCH-002` FORBIDS A SECOND STOCK ENGINE** and this is the file that is already the
     *      one. `Inv005ReservationPointTest::DECLARED_STOCK_MUTATORS` declares the five files that
     *      may write these two columns; a sixth would be a new entry in that census for a write
     *      that belongs in an existing one.
     *   3. **THE SHAPE IS THE SAME SHAPE.** One atomic conditional UPDATE, no transaction, no lock,
     *      no count -- exactly what {@see decrementProductStock()} does. The predicate differs and
     *      nothing else does.
     *
     * **IT IS A CONDITIONAL DELTA AND NOT AN ABSOLUTE SET, WHICH IS THE DESIGN DECISION WORTH
     * READING.** `$expected` is the figure the merchant was SHOWN. The write requires the column to
     * still hold it, so:
     *
     *   - nothing moved  -> the delta applies and the column becomes exactly what was counted;
     *   - a sale moved it -> **0 rows affected**, {@see FIGURE_MOVED}, and not one unit is written.
     *
     * An absolute `update(['product_stock' => 7])` cannot tell those apart, so it would silently
     * resurrect a unit that had just been sold. The conditional form is also why this needs no
     * transaction and no row lock: the decision and the write are ONE statement, so there is no
     * window and no snapshot to pin. That is the same reason the hold-release door needs neither,
     * and the opposite of the coupon-cap shape, where the decision rests on a COUNT over rows other
     * writers add to and a plain read inside a transaction answers a pinned snapshot.
     *
     * **A NULL COLUMN IS REFUSED RATHER THAN WRITTEN, deliberately.** The migration declares
     * `integer default 0` and not nullable, but the migrations are not the schema. If a column
     * reads NULL, `where($column, 0)` matches nothing, so this answers {@see FIGURE_MOVED} and
     * writes nothing -- fail-closed. The alternative, a NULL-aware predicate, would then hand
     * `increment()` a NULL and MySQL answers `NULL + 5` with NULL, i.e. it would silently erase the
     * figure it was asked to correct.
     *
     * @param  \App\Models\Product|\App\Models\ProductVariant|null $model The line being counted. A
     *         `ProductVariant` counts `product_variants.stock`; anything else counts the product's
     *         own `products.product_stock`, because a matrix product SELLS from the variant row and
     *         filing a variant's count under its parent would be a figure about a different line.
     * @param  mixed $counted  What the merchant counted. **Zero is legal** -- "I counted none" is a
     *                         statement, which is why this does not use `normaliseQuantity()`.
     * @param  mixed $expected The figure the merchant was shown, captured when the screen rendered.
     * @return array{applied: bool, reason: string, quantity: int, remaining: ?int} `quantity` is the
     *         SIZE of the correction, never its direction: the direction is the pair of figures and
     *         a signed quantity is the one thing `D-15` forbids anybody being able to add up.
     */
    public function applyCountedStock($model, $counted, $expected, array $evidence = []): array
    {
        $countedUnits = $this->normaliseCount($counted);
        $expectedUnits = $this->normaliseCount($expected);

        if ($model === null || empty($model->id) || $countedUnits === null || $expectedUnits === null) {
            return $this->result(false, self::SKIPPED, 0, null);
        }

        [$class, $column] = $model instanceof ProductVariant
            ? [ProductVariant::class, 'stock']
            : [Product::class, 'product_stock'];

        $delta = $countedUnits - $expectedUnits;

        if ($delta === 0) {
            /*
             * NOTHING TO WRITE -- AND STILL NOT A SUCCESS, because "your count agrees with the
             * record" and "your count agrees with a record that has since changed" are different
             * facts and the merchant acts differently on each. So the premise is checked even here:
             * a read, because there is nothing to make conditional.
             */
            $stillThere = $class::query()
                ->whereKey($model->id)
                ->where($column, $expectedUnits)
                ->exists();

            return $this->result(
                false,
                $stillThere ? self::UNCHANGED : self::FIGURE_MOVED,
                0,
                $stillThere ? $expectedUnits : null
            );
        }

        /*
         * THE OPTIMISTIC PREDICATE AND THE WRITE ARE ONE STATEMENT. `increment`/`decrement` rather
         * than `update(['…' => $counted])` for two reasons: the delta form cannot resurrect a unit
         * sold since the read even if the predicate were ever relaxed, and
         * `Inv005ReservationPointTest::MUTATION_PATTERNS` recognises `increment`/`decrement` -- an
         * `update([...])` here would be a stock write the stock-writer census could not see.
         */
        $query = $class::query()->whereKey($model->id)->where($column, $expectedUnits);

        $affected = $delta > 0
            ? $query->increment($column, $delta)
            : $query->decrement($column, -$delta);

        if ($affected === 0) {
            Log::warning('INV-003: counted stock not applied: the figure had moved', [
                'model' => $class,
                'id' => $model->id,
                'counted' => $countedUnits,
                'expected_at_read_time' => $expectedUnits,
            ]);

            return $this->result(false, self::FIGURE_MOVED, abs($delta), null);
        }

        /* THE CACHE FLUSH AND THE IN-MEMORY REFRESH, both inherited rather than re-stated. */
        $remaining = $this->refreshStock($model, $class, $column);

        return $this->result(true, self::APPLIED, abs($delta), $remaining);
    }

    /**
     * `INV-003` — AN ADJUSTMENT: MOVE THE RECORDED FIGURE BY A SIGNED NUMBER OF UNITS.
     *
     * The other half of what the plan's *"stocktakes and adjustments"* names, and a DIFFERENT
     * operation from {@see applyCountedStock()} rather than a wrapper over it:
     *
     *   - a **count** says *"the shelf holds 7"*, so it is only meaningful against the figure the
     *     merchant was shown and is refused if that figure has moved;
     *   - an **adjustment** says *"two of these were damaged"*, which is true whatever the column
     *     currently reads. Making it conditional would refuse a correct write-off because an
     *     unrelated sale happened while the merchant typed, and the merchant would have no idea why.
     *
     * So this one carries NO optimistic predicate, and the only guard on a removal is that there are
     * enough units to remove -- `where($column, '>=', $units)`, the same conditional UPDATE
     * {@see decrementProductStock()} uses with `requireAvailability`. A merchant writing off more
     * than they have is answered rather than driven below zero on the screen whose purpose is to
     * make the figure match reality.
     *
     * **WHY THIS IS NOT `restoreProductStock()`.** That method's own docblock says it is *"a
     * correction of this service's own effect, not a general stock-adjustment API"* -- it exists to
     * undo a decrement whose order could not be written, and it records a `stock_movements` row
     * with `direction = in`. Reusing it for a merchant's adjustment would contradict a stated
     * contract and would file a merchant's edit among the order movements, which is exactly the
     * separation `stock_corrections` was created to keep: `StockMovement::movedOutFor()`'s fallback
     * COUNTS an order's rows to decide whether the order was observed at all, and every row that
     * does not belong to an order is a row some predicate has to remember to exclude.
     *
     * **NOTHING IS RECORDED FROM HERE.** The correction row is the DOOR's to write, because only
     * the door knows which of {@see \App\Services\StockCorrections::ADJUSTMENT_EVENTS} the merchant
     * chose and what they typed as a note. This method writes one column and answers what it did.
     *
     * @param  \App\Models\Product|\App\Models\ProductVariant|null $model See {@see applyCountedStock()}.
     * @param  mixed $delta Signed. Negative removes, positive adds, zero is {@see SKIPPED}.
     * @return array{applied: bool, reason: string, quantity: int, remaining: ?int}
     */
    public function adjustStock($model, $delta, array $evidence = []): array
    {
        if (! is_numeric($delta)) {
            return $this->result(false, self::SKIPPED, 0, null);
        }

        $signed = (int) $delta;
        $units = abs($signed);

        if ($model === null || empty($model->id) || $units === 0) {
            return $this->result(false, self::SKIPPED, 0, null);
        }

        [$class, $column] = $model instanceof ProductVariant
            ? [ProductVariant::class, 'stock']
            : [Product::class, 'product_stock'];

        $query = $class::query()->whereKey($model->id);

        if ($signed < 0) {
            $affected = $query->where($column, '>=', $units)->decrement($column, $units);

            if ($affected === 0) {
                /*
                 * INSUFFICIENT AND NOT "the row is gone": both answer 0 affected rows here, and the
                 * door tells them apart by having already confirmed the row exists and belongs to
                 * the store. That confinement is the door's job and is not repeated here -- a
                 * second copy of a tenancy check is a second chance to get it wrong once.
                 */
                Log::warning('INV-003: stock adjustment refused: not enough units to remove', [
                    'model' => $class,
                    'id' => $model->id,
                    'requested_removal' => $units,
                ]);

                return $this->result(false, self::INSUFFICIENT, $units, null);
            }
        } else {
            $affected = $query->increment($column, $units);

            if ($affected === 0) {
                return $this->result(false, self::SKIPPED, $units, null);
            }
        }

        $remaining = $this->refreshStock($model, $class, $column);

        return $this->result(true, self::APPLIED, $units, $remaining);
    }

    /**
     * A COUNT, WHICH MAY BE ZERO -- unlike {@see normaliseQuantity()}, which is for a quantity of
     * units MOVING and for which zero means "nothing to do".
     *
     * A negative count is refused: a shelf cannot hold fewer than none, and accepting one would let
     * a merchant drive the recorded figure below zero through a screen whose whole purpose is to
     * make it match reality.
     */
    private function normaliseCount($count): ?int
    {
        if (! is_numeric($count)) {
            return null;
        }

        $units = (int) $count;

        return $units >= 0 ? $units : null;
    }

    /**
     * WHY DID THE ATOMIC `UPDATE` REFUSE? -- `INV-002`, 2026-12-06.
     *
     * The coordinator's condition for the binding ruling is a shopper sentence: *"a unit held for
     * someone else is not 'out of stock', and a merchant looking at the screen must be able to tell
     * the difference between nothing on the shelf and everything promised"*. The gate answers only
     * *"0 rows"*, which is the same answer for both facts, so this separates them.
     *
     * **IT RUNS ONLY AFTER THE REFUSAL AND IT CANNOT CHANGE IT.** The decision was made by the
     * statement's own predicate; this is a read taken afterwards to choose words. So the read being
     * one moment later than the write is harmless here in exactly the way it would be fatal in a
     * guard -- which is the distinction `StockHolds::BINDING_SQL` was measured on.
     *
     * TWO EXISTING LOG MESSAGES ARE PRESERVED VERBATIM, not rephrased: both are rows in
     * `docs/security/P01-OBSERVABILITY-INVENTORY.md` with a stated destination and reader, and
     * `SecurityLogInventoryTest` ratchets that document in BOTH directions -- so rewording one here
     * would redden a required gate as a deleted line, and the merchant's own saved searches would
     * stop matching. The third message is new and is declared there with the other two.
     */
    private function classifyRefusal(
        bool $bound,
        string $modelClass,
        mixed $rowId,
        string $column,
        int $quantity,
        mixed $storeId,
        int $productId,
        int $variantId,
        array $evidence
    ): string {
        $recorded = null;

        if ($bound) {
            $recorded = $modelClass::query()->whereKey($rowId)->value($column);
        }

        if ($bound && $recorded !== null && (int) $recorded >= $quantity) {
            Log::warning('INV-002: stock decrement refused because the units are held for other orders', [
                'model' => $modelClass,
                'id' => $rowId,
                'product_id' => $productId,
                'variant_id' => $variantId,
                'requested_quantity' => $quantity,
                'stock_after_the_refusal' => (int) $recorded,
                'held_against_a_sale' => StockHolds::bindingHeldFor($storeId, $productId, $variantId),
                'binding_policy' => StockHolds::bindingPolicyFor($storeId),
                'order_id' => $evidence['order_id'] ?? null,
            ]);

            return self::HELD_FOR_OTHERS;
        }

        if ($modelClass === ProductVariant::class) {
            Log::warning('Variant stock decrement rejected: insufficient stock', [
                'variant_id' => $rowId,
                'product_id' => $productId,
                'requested_quantity' => $quantity,
                'stock_at_read_time' => $recorded,
            ]);

            return self::INSUFFICIENT;
        }

        Log::warning('Stock decrement rejected: insufficient stock', [
            'product_id' => $rowId,
            'requested_quantity' => $quantity,
            'stock_at_read_time' => $recorded,
        ]);

        return self::INSUFFICIENT;
    }

    /**
     * Whether this row forbids being ordered below its stock.
     *
     * ONE QUESTION, ASKED IN ONE PLACE — `App\Support\Commerce\BackorderPolicy::permitsOversell()`,
     * which owns the whole decision and its reasons.
     *
     * **THIS USED TO BE THE PERMISSIVE DEFAULT, AND THE OWNER'S `J74` OF 2026-12-02 INVERTED IT**
     * (*"Overselling must require explicit permission"*). It was
     *
     *     return ($model->stock_order_status ?? null) === 'not_allow';
     *
     * so one exact word refused and **everything else permitted** — NULL, the integer `0` the
     * variant writers defaulted to, a typo. The docblock at the head of this class still describes
     * that reading under "BACKORDERS ARE PRESERVED" and the paragraph has been corrected there; the
     * backorder feature itself is preserved exactly, because `notify_customer` and `allow` are
     * explicit permission and still permit. What changed is the answer for a row nobody chose for.
     *
     * The DELEGATION is the point: `BackorderPolicy` is also the write-side resolver
     * (`forCreate()`/`forUpdate()`), so the words that grant permission on read are the same object
     * as the words a writer may store. A second literal here would be a second vocabulary for a
     * column that decides whether a shop can oversell.
     *
     * `$requireAvailability` and `$allowOversell` are untouched: the manual merchant-admin writer
     * keeps its own stricter rule, and a post-capture writer keeps decrementing for an order whose
     * money is already taken.
     */
    private function mustNotOversell($model): bool
    {
        return ! \App\Support\Commerce\BackorderPolicy::permitsOversell($model);
    }

    /**
     * Coerce a cart quantity to a positive integer, or null when there is
     * nothing to decrement.
     *
     * A zero or negative quantity is NOT passed to `decrement()`: a negative one
     * would INCREASE stock, which is how a tampered quantity could mint
     * inventory.
     */
    private function normaliseQuantity($qty): ?int
    {
        if (!is_numeric($qty)) {
            return null;
        }

        $quantity = (int) $qty;

        return $quantity > 0 ? $quantity : null;
    }

    /**
     * Re-read the post-decrement value into the caller's model instance.
     *
     * `decrement()` is a direct UPDATE, so the in-memory attribute is stale
     * afterwards and the caller's low-stock / out-of-stock thresholds would be
     * evaluated against the pre-order figure. The original is synced too, so a
     * later `save()` on the same instance cannot write the stale value back.
     *
     * The model cache is flushed explicitly because an UPDATE issued through the
     * query builder does not fire the Eloquent events the Cachable trait hooks,
     * whereas the `save()` this replaces did.
     */
    private function refreshStock($model, string $modelClass, string $column): ?int
    {
        $this->flushModelCache($modelClass);

        $fresh = $modelClass::query()->whereKey($model->id)->value($column);

        if ($fresh === null) {
            return null;
        }

        $model->{$column} = $fresh;

        if (method_exists($model, 'syncOriginalAttribute')) {
            $model->syncOriginalAttribute($column);
        }

        return (int) $fresh;
    }

    /**
     * Drop the model cache for a class, tolerating any package difference.
     *
     * A cache flush failing must never fail a checkout, so this is advisory:
     * worst case a cart shows a stale stock figure for one cache lifetime,
     * which is the behaviour that already exists everywhere else.
     */
    /**
     * E13 / D-30 — write one line of stock evidence, if the caller supplied a context.
     *
     * **NO CONTEXT, NO ROW, AND THAT IS DELIBERATE.** `$evidence` carries `store_id`, `order_id` and
     * `reason`, and only a caller that knows which order it is acting for can supply them. A
     * movement recorded without an order is not evidence for E13 — it cannot answer "did THIS order
     * move stock?" — and recording one anyway would put rows in the table that look like answers and
     * are not. So an un-threaded call site records nothing, and `StockMovement::movedOutFor()` then
     * answers UNKNOWN for that order, which is the honest result and the one D-15 requires a caller
     * to refuse on.
     *
     * `StockMovementEvidenceTest::test_the_shared_trait_threads_a_token_at_every_stock_call` is
     * what stops that silence becoming permanent for the checkout path: it pins the six call
     * sites in `AppliesCartStockChanges`. **IT DOES NOT COVER THE RESTORE SITES** --
     * OrderController's return loop, Order::product_return, OrderRefundController and
     * PaymentService thread no context, so their movements are not recorded. That is stated
     * here rather than implied, because the previous version of this paragraph named a
     * `StockMovementCoverageTest` THAT DOES NOT EXIST -- a claim about the filesystem, which
     * CLAUDE.md's own section 6 records as having been wrong in both directions before. Found
     * by independent review.
     */
    /**
     * `INV-001` / `INV-007` — RECORD WHICH WAREHOUSE GAVE UP THE UNITS. ADDITIVE, AND A NO-OP FOR
     * EVERY STORE THAT HAS NOT CONFIGURED ONE.
     *
     * Plan text, verbatim from `docs/development/master-plan/DECISION-ID-REGISTER.md` §04-B:
     *
     *     INV-001  مستودع افتراضي واحد مع إمكانية تعدد المستودعات.
     *     INV-007  اختيار مستودع التنفيذ تلقائياً مع تعديل مصرح به.
     *
     * **IT CANNOT CHANGE WHAT THIS SERVICE DOES.** It runs AFTER the conditional
     * `UPDATE ... WHERE product_stock >= ?` has already decided whether the sale may proceed, it
     * writes only to `product_warehouse_stock`, and it returns nothing — so neither the stock
     * figure, the oversell decision, the returned array nor the movement record can be affected by
     * it. `WarehouseStockSourcingTest::test_an_allocation_cannot_make_a_sale_succeed_or_fail` drives
     * both directions of that, and `test_a_store_with_no_warehouses_behaves_exactly_as_before`
     * asserts the byte-for-byte control with a positive control beside it.
     *
     * **A REFUSED DECREMENT NEVER REACHES HERE**, by position: both call sites are past the
     * `$affected === 0` return. Crediting a sourcing for a sale that did not happen would take units
     * off a depot for nothing.
     *
     * **THE STORE COMES FROM THE DECREMENTED ROW, NEVER FROM `$evidence`.** `$evidence['store_id']`
     * is written by `AppliesCartStockChanges::stockEvidence()` from `$model->store_id` and is
     * trustworthy there, but it is an ARRAY a caller composes and this method is reachable from six
     * call sites plus every vendored module. Reading the row's own `store_id` makes a wrong claim
     * unable to matter — CLAUDE.md §1: a tenant predicate built from caller-supplied input is not a
     * tenant check, and that shape has produced four separate defects here.
     * `test_a_claimed_store_cannot_reach_another_tenants_allocation` drives the hostile case.
     *
     * **NO STORE, NO SOURCING.** A `product_variants` row with a NULL `store_id` — a live open
     * owner decision recorded in `AppliesCartStockChanges`'s docblock — has no tenant to attribute
     * units to, and inventing one would put a row where another tenant's query might read it. It is
     * also unreachable: `WarehouseInventory::allocate()` refuses such a row, so there is nothing
     * there to source. Both halves are asserted together.
     *
     * **IT NEVER THROWS.** The stock write has already happened, so raising here would turn a
     * successful order into an error after money may have been taken — the F121/F123 shape this
     * project has been bitten by twice, and the reason `StockMovement::record()` has the same
     * posture. The degraded state is CONSISTENT rather than merely survivable: units whose sourcing
     * was not recorded stay attributed to the default warehouse's derived remainder, which is a true
     * statement about a store that has not recorded otherwise.
     *
     * `$evidence['warehouse_id']` carries `INV-007`'s override and
     * `$evidence['warehouse_override_by']` the principal who must be authorised for it;
     * `WarehouseSelector` refuses a foreign warehouse before it asks the permission, so neither can
     * be used to reach another tenant. **No shipped caller threads either yet** — the fulfilment /
     * picking surface `ORD-008` asks for does not exist, and inventing one is that requirement's
     * work rather than this one's.
     *
     * @param  mixed $model     the Product or ProductVariant just decremented
     * @param  bool  $isVariant which of the two, rather than an instanceof on a mocked model
     */
    private function sourceFromWarehouse($model, bool $isVariant, int $quantity, array $evidence): void
    {
        try {
            if ($quantity <= 0 || ! \App\Services\WarehouseInventory::available()) {
                return;
            }

            $storeId = (int) ($model->store_id ?? 0);

            if ($storeId <= 0) {
                return;
            }

            $productId = $isVariant ? (int) ($model->product_id ?? 0) : (int) ($model->id ?? 0);
            $variantId = $isVariant ? (int) ($model->id ?? 0) : \App\Services\WarehouseInventory::NO_VARIANT;

            if ($productId <= 0) {
                return;
            }

            $plan = \App\Support\Commerce\WarehouseSelector::planFor(
                $storeId,
                $productId,
                $variantId,
                $quantity,
                $evidence['warehouse_override_by'] ?? null,
                /* `FILTER_VALIDATE_INT` rather than `is_numeric`, which the tenancy skill names
                   explicitly: `is_numeric('5.9')` is TRUE and `(int) '5.9'` is 5, so a caller's
                   near-miss would silently become a real warehouse id. It cannot cross a tenant
                   either way -- `WarehouseSelector` refuses a warehouse the store does not own --
                   but parsing strictly removes the need to rely on that. */
                filter_var($evidence['warehouse_id'] ?? null, FILTER_VALIDATE_INT) ?: null
            );

            foreach ($plan['lines'] as $line) {
                \App\Services\WarehouseInventory::sourceFrom(
                    $storeId,
                    (int) $line['warehouse_id'],
                    $productId,
                    $variantId,
                    (int) $line['units']
                );
            }
        } catch (\Throwable $theSourcingCouldNotBeRecorded) {
            \App\Support\Database\RetriedTransaction::rethrowIfLost($theSourcingCouldNotBeRecorded);
            Log::warning('Warehouse sourcing was not recorded for a stock decrement', [
                'store_id' => $model->store_id ?? null,
                'is_variant' => $isVariant,
                'id' => $model->id ?? null,
                'quantity' => $quantity,
                'error' => $theSourcingCouldNotBeRecorded->getMessage(),
            ]);
        }
    }

    private function recordMovement(array $evidence, array $movement): void
    {
        /*
         * A STORE IS REQUIRED. An order id OR a correlation token is required -- the token is how a
         * PLACEMENT path records a movement that happens before `new Order()` exists, which
         * `AppliesCartStockChanges::decrementStockOrFail()`'s own comment confirms is the real
         * ordering. Without either, the row could not be attributed to anything and would look like
         * an answer without being one.
         */
        if (empty($evidence['store_id'])) {
            return;
        }

        if (empty($evidence['order_id']) && empty($evidence['correlation_token'])) {
            return;
        }

        \App\Services\StockMovement::record(array_merge($movement, [
            'store_id' => $evidence['store_id'],
            'order_id' => $evidence['order_id'] ?? null,
            'reason' => $evidence['reason'] ?? null,
            'correlation_token' => $evidence['correlation_token'] ?? null,
        ]));
    }

    private function flushModelCache(string $modelClass): void
    {
        try {
            $instance = new $modelClass();

            if (method_exists($instance, 'flushCache')) {
                $instance->flushCache();
            }
        } catch (\Throwable $e) {
            Log::warning('Could not flush the model cache after a stock change', [
                'model' => $modelClass,
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function result(bool $applied, string $reason, int $quantity, ?int $remaining): array
    {
        return [
            'applied' => $applied,
            'reason' => $reason,
            'quantity' => $quantity,
            'remaining' => $remaining,
        ];
    }
}
