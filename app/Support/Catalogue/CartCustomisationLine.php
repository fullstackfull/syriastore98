<?php

namespace App\Support\Catalogue;

use App\Services\ProductCustomisations;

/**
 * `PRD-004` — THE ONE PLACE THE `customisation` KEY IS WRITTEN ONTO A BASKET LINE.
 * =================================================================================================
 *
 *     PRD-004  حفظ خيارات التخصيص والسعر في سجل الطلب.
 *              Store the customisation choice and its price in the order record
 *
 * The CHOICE half. The PRICE half is `PRICE-003`'s and is owned by the pricing lane: no table in
 * this feature carries a price column, nothing here reads or computes an amount, and
 * {@see \App\Support\Catalogue\CustomisationOrderLine} says the same in the other direction.
 *
 * -------------------------------------------------------------------------------------------------
 * WHY THIS DELIVERS "IN THE ORDER RECORD" WITHOUT TOUCHING AN ORDER WRITER
 * -------------------------------------------------------------------------------------------------
 *
 * `orders.product_json` is `json_encode()` of the `product_list` the two cart readers build, copied
 * verbatim by `PaymentController`, `Api\ApiController::place_order()` and the seven gateway return
 * handlers — **nine near-copies of one checkout block**. An additive per-line key written by both
 * readers is therefore on every line of every order placed afterwards, and a change to one of the
 * nine would have had to be a change to all nine. `availability` / `availability_note` (`INV-006`)
 * and `bundle` (`J62`) are the two precedents, and they are the reason this shape is not a guess.
 *
 * **BOTH READERS, NOT ONE.** `CartController::cart_list_sidebar()` reads
 * `Cart::cart_list_cookie()` for a guest and `Api\ApiController::cart_list()` for a signed-in
 * shopper, and the two feed the same views and the same checkout. Writing one arm only would have
 * recorded half the shoppers' engravings and silently dropped the rest — the measured shape of
 * `GAP-241`'s own first fix.
 *
 * -------------------------------------------------------------------------------------------------
 * THE SNAPSHOT IS TAKEN FROM THE STORED ROWS, WHICH ALREADY HOLD SNAPSHOTS
 * -------------------------------------------------------------------------------------------------
 *
 * `product_customisation_values.label_snapshot` and `type_snapshot` were written when the shopper
 * answered, so a merchant renaming or withdrawing a field does not rewrite a past receipt. This
 * method copies THOSE, never the live {@see \App\Models\ProductCustomisation} definition — which
 * would reintroduce exactly the rewriting those two columns exist to prevent.
 *
 * -------------------------------------------------------------------------------------------------
 * THE TENANT COMES FROM THE ROW, AND THE ROW IS THE ONLY ARGUMENT
 * -------------------------------------------------------------------------------------------------
 *
 * The store is read off the basket line itself (`carts.store_id`), never from a request, a session
 * or `getCurrentStore()`. Both callers are inside a loop over rows they have already constrained
 * to one store, so there is nothing caller-supplied in the predicate — CLAUDE.md's *"a tenant
 * predicate built from caller-supplied input is not a tenant check"*, and `getCurrentStore()`
 * reads the `web` guard, which is null for a shopper and answers for the WRONG store for a shopper
 * who also holds a panel login.
 *
 * `ProductCustomisations::forCart()` carries the `store_id` limb itself, so a crafted or stale cart
 * id cannot pull another store's answers onto this line.
 *
 * -------------------------------------------------------------------------------------------------
 * ABSENT-SAFE, WHICH IS WHAT MAKES THE ADDITION INVISIBLE WHERE THE FEATURE IS NOT PRESENT
 * -------------------------------------------------------------------------------------------------
 *
 * `ProductCustomisations::available()` asks the LIVE schema, so with the tables absent this returns
 * `[]` and the key is an empty array on every line. An ordinary line is `[]` too. No existing key
 * moves, and no client's reading of one changes — this is the storefront API (`api/{slug}/...`),
 * not the admin app's `api/admin/...`, and the Flutter contract suite is run against the change
 * regardless.
 *
 * ONE QUERY PER LINE, like `bundle` beside it. The basket loop is already per-line
 * (`Product::ProductPrice()`, `ProductVariant::find()`, a tax read), a basket is a handful of rows,
 * and the alternative — hoisting a grouped read above a loop whose own `continue` arms decide which
 * lines survive — would put the tenant predicate further from the row it is about for no measurable
 * gain.
 */
final class CartCustomisationLine
{
    /**
     * What the shopper asked for on one basket line, ready to be `json_encode()`d with it.
     *
     * @param  mixed  $cartRow  one `App\Models\Cart` row, as the two readers' loops hold it
     * @return list<array{label: string, type: string, value: string, file_path: string}>
     */
    public static function forLine(mixed $cartRow): array
    {
        if (! is_object($cartRow)) {
            return [];
        }

        $cartId = $cartRow->id ?? null;
        $storeId = $cartRow->store_id ?? null;

        if (empty($cartId) || empty($storeId)) {
            return [];
        }

        $entries = [];

        foreach (ProductCustomisations::forCart($storeId, $cartId) as $row) {
            $label = trim((string) $row->label_snapshot);
            $value = trim((string) $row->value);
            $path = trim((string) $row->file_path);

            // A field the shopper left blank is not an answer, and printing its label alone would
            // read as "they chose nothing for this" on a receipt. The same rule as the reader's.
            if ($label === '' || ($value === '' && $path === '')) {
                continue;
            }

            $entries[] = [
                'label' => $label,
                'type' => trim((string) $row->type_snapshot),
                'value' => $value,
                'file_path' => $path,
                /*
                 * `PRICE-003` / `PRD-004` — THE PRICE HALF, WHICH THIS CLASS'S HEADER USED TO SAY
                 * WAS ABSENT. It is the amount `ProductCustomisations::put()` recorded when the
                 * shopper answered, copied verbatim: the THIRD snapshot, read exactly as `label`
                 * and `type` are, and for the same reason.
                 *
                 * ALWAYS PRESENT AND `'0.00'` WHEN NOTHING WAS CHARGED, unlike the conditional
                 * keys elsewhere on the line. The reason is the opposite of theirs: this key sits
                 * INSIDE the `customisation` array, which is itself conditional and is `[]` on
                 * every ordinary line, so no pre-feature order line gains a key. Inside an array
                 * that only a personalised line has, a stable shape is worth more than a byte —
                 * `CustomisationOrderLine` and the Flutter reader both treat a missing key as zero
                 * anyway, which is what keeps an order answered before this column byte-compatible.
                 */
                CustomisationSurcharge::KEY => CustomisationSurcharge::cleanAmount($row->surcharge ?? null)
                    ?? CustomisationSurcharge::NONE,
            ];
        }

        return $entries;
    }
}
