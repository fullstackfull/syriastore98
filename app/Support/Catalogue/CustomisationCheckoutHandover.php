<?php

namespace App\Support\Catalogue;

use App\Models\Cart;
use App\Services\ProductCustomisations;
use Illuminate\Support\Facades\Log;

/**
 * `PRD-004` — HAND THE SHOPPER'S ANSWERS FROM THE BASKET TO THE ORDER THEY BECAME.
 * =================================================================================================
 *
 * `ProductCustomisations::attachCartToOrder()` has existed since `PRD-003` and **had no caller in
 * `app/`** — measured before this slice. So the engraving the shopper typed was recorded against a
 * basket line that the very next statement deleted, and nothing ever told the merchant what to
 * make. This class is the caller, and there are exactly three places it belongs.
 *
 * -------------------------------------------------------------------------------------------------
 * WHY HERE, AND WHY NOT ONE LINE EARLIER OR LATER
 * -------------------------------------------------------------------------------------------------
 *
 * The three sites are the `clearCartLines($cartLinesToClear)` calls — `PaymentService` and two in
 * `PaymentController` — each immediately after its `DB::commit()`. That position is forced from
 * both sides:
 *
 *   * **AFTER THE COMMIT.** `attachCartToOrder()` checks that the destination order exists and
 *     belongs to the store; inside the transaction, on a rollback, the answers would have been
 *     stamped with an order id that never existed.
 *   * **BEFORE THE DELETE.** `$cartLinesToClear` holds IDENTITY TUPLES (customer or cookie,
 *     product, variant, store) and not cart ids, so the rows have to still be there to be
 *     resolved. One statement later they are gone, and `product_customisation_values` has no
 *     foreign key — the answers would orphan silently rather than cascade.
 *
 * -------------------------------------------------------------------------------------------------
 * THE SAME PREDICATE AS THE DELETE, CHARACTER FOR CHARACTER, AND THAT IS THE WHOLE CORRECTNESS
 * ARGUMENT
 * -------------------------------------------------------------------------------------------------
 *
 * {@see cartIdsFor()} builds the query `clearCartLines()` builds: the three column limbs, then
 * `forCustomer()` for a signed-in shopper or `forGuestCookie()` for a guest, and `continue` when
 * it is neither — never against `0`, which would match every guest row. Any divergence between the
 * two predicates is the defect: a wider one here would re-point an answer belonging to a line that
 * is NOT part of this order, and a narrower one would leave an answer on a row about to vanish.
 * `P1-SEC-23`/`24` is why the tuple carries `auth('customers')->id()` and the cart cookie rather
 * than `$request->customer_id` — this class reads the tuple and adds nothing of its own.
 *
 * The store comes from the tuple (`$store->id` at the accumulation site, server-derived), ids are
 * grouped BY store, and `attachCartToOrder()` then refuses any group whose store does not own the
 * order. Nothing here is caller-supplied.
 *
 * -------------------------------------------------------------------------------------------------
 * ADVISORY, WITH THE SAME FAILURE DIRECTION AS THE DELETE IT PRECEDES
 * -------------------------------------------------------------------------------------------------
 *
 * The money has already moved and the order is committed, so this must never throw: a failure is
 * logged and checkout continues. **It is also not the only record.**
 * {@see \App\Support\Catalogue\CartCustomisationLine} wrote the answers onto the line itself, so
 * they are in `orders.product_json` whatever happens here — a failed handover costs the merchant's
 * per-order "what to make" read, not the record of what was bought. That is why the weaker
 * guarantee is acceptable at this point in the checkout and would not have been one statement
 * earlier.
 */
final class CustomisationCheckoutHandover
{
    /**
     * Re-point this checkout's basket answers at the order. Returns how many rows moved.
     *
     * @param  list<array{customer_id?: mixed, cookie_session_id?: mixed, product_id?: mixed, variant_id?: mixed, store_id?: mixed}>  $lines  `$cartLinesToClear`, untouched
     * @param  mixed  $order  the committed order
     */
    public static function fromCartLines(array $lines, mixed $order): int
    {
        try {
            if (! is_object($order) || empty($order->id) || $lines === []) {
                return 0;
            }

            if (! ProductCustomisations::available()) {
                return 0;
            }

            /** @var array<int, list<int>> $byStore */
            $byStore = [];

            foreach ($lines as $line) {
                $storeId = filter_var($line['store_id'] ?? null, FILTER_VALIDATE_INT);

                if ($storeId === false || $storeId <= 0) {
                    continue;
                }

                foreach (self::cartIdsFor($line) as $cartId) {
                    $byStore[$storeId][] = $cartId;
                }
            }

            $moved = 0;

            foreach ($byStore as $storeId => $cartIds) {
                $moved += ProductCustomisations::attachCartToOrder(
                    $storeId,
                    array_values(array_unique($cartIds)),
                    $order->id
                );
            }

            return $moved;
        } catch (\Throwable $e) {
            Log::error('Could not hand a basket personalisation over to its committed order', [
                'order_id' => is_object($order) ? ($order->id ?? null) : null,
                'error' => $e->getMessage(),
            ]);

            return 0;
        }
    }

    /**
     * The `carts.id` values one identity tuple names — the rows `clearCartLines()` is about to
     * delete, found with the predicate it uses.
     *
     * @param  array<string, mixed>  $line
     * @return list<int>
     */
    private static function cartIdsFor(array $line): array
    {
        $query = Cart::where('product_id', $line['product_id'] ?? null)
            ->where('variant_id', $line['variant_id'] ?? null)
            ->where('store_id', $line['store_id'] ?? null);

        // A customer's lines by id, a guest's by their cart cookie, neither -> nothing (never
        // against 0). Identical to clearCartLines(); see this class's docblock.
        if (is_numeric($line['customer_id'] ?? null) && (int) $line['customer_id'] > 0) {
            $query->forCustomer((int) $line['customer_id']);
        } elseif (is_string($line['cookie_session_id'] ?? null) && $line['cookie_session_id'] !== '') {
            $query->forGuestCookie($line['cookie_session_id']);
        } else {
            return [];
        }

        return array_values(array_map('intval', $query->pluck('id')->all()));
    }
}
