<?php

namespace App\Support\Commerce;

use App\Models\Product;
use App\Services\ProductComplements;

/**
 * OWNER DIRECTIVE `PRD-005` CLAUSE (iii) — THE SHOPPER'S SIDE OF «منتجات مكملة», ON EVERY SURFACE
 * THEY CAN BUY FROM. THE ONLY PLACE A SUGGESTION'S AVAILABILITY IS DECIDED.
 * =================================================================================================
 *
 * `PRD-005` is *"fixed and flexible bundles, and complementary products"*. The merchant screen
 * (`ProductComplementController`), the storage (`ProductComplements`) and the PRODUCT-PAGE grid
 * (`front_end/pages/complementary-products.blade.php`) already existed and are **not** re-done
 * here — measured before writing a line, and the measurement is the reason this class is small:
 * `HomeController::product_detail()` already calls `ProductComplements::forStorefront()`.
 *
 * What did not exist is the rest of the journey. A suggestion that only ever appears on the page of
 * the product it hangs off is a suggestion the shopper has already decided against: they came for
 * that product, they read its page, and by the time they are in the basket the shop has stopped
 * mentioning the thing it says goes with it. So this class adds the two surfaces a shopper actually
 * buys from — the basket and the checkout summary — and it adds the one thing the product-page grid
 * never said: **whether the suggested item can be bought at all**.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT THIS CLASS DOES NOT DO, AND WHY EACH ONE IS SOMEBODY ELSE'S
 * -------------------------------------------------------------------------------------------------
 *
 *   1. **It does not decide what complements what.** `ProductComplements::forStorefront()` does,
 *      and it carries both store predicates (`product_complements.store_id` AND the target's
 *      `products.store_id`) plus `status = 1`. Re-deriving the set here would be a second
 *      definition of a merchant's own list.
 *   2. **It issues NO raw query.** Everything comes from `forStorefront()` and from the basket
 *      slice the view already holds. That is a deliberate constraint rather than a coincidence:
 *      `RawQueryTenancyInventoryTest` is a counted inventory of every raw statement in `app/`, and
 *      a new `DB::table()` here would have moved its per-directory total and its per-table map.
 *      The cost is one indexed read per basket line, on a page that already issues a query per
 *      line, and {@see forBasket()} bounds the scan.
 *   3. **It prices nothing.** A complement is sold at its own price. If the merchant has named a
 *      pricing rule that happens to cover it, the existing engine applies it when the line is in
 *      the basket — the same engine the bundle work routes through — and this class never reads a
 *      rule, a discount or a total. A test asserts the absence over this file's source.
 *   4. **It writes no basket row.** `ComplementBasketController::add()` forwards to
 *      `CartController::product_cartlist()`, the shop's one add-to-basket writer, so a suggestion
 *      is added by exactly the path the product page's own button uses — with its quantity
 *      validation, its `P4-F003` store comparison, its stock refusals and its cookie handling.
 *      An "add" that bypassed it would be a second basket concept, which the directive forbids.
 *   5. **It does not refuse a sale.** {@see forBasket()} and {@see forProduct()} answer whether an
 *      item is OFFERABLE, which is a question about what to render. The gate stays
 *      `PaymentController::assertStockAvailable()` and `product_cartlist()`'s own checks.
 *
 * -------------------------------------------------------------------------------------------------
 * ITS OWN TWO SENTENCES, AND WHY THEY ARE NOT ALIASES OF THE BUNDLE ONES
 * -------------------------------------------------------------------------------------------------
 *
 * `BundleRefusalMessages` says *"One of the items in this bundle is out of stock, so the bundle
 * cannot be completed right now."* That sentence is TRUE OF A BUNDLE and false of a suggestion: a
 * complement being out of stock stops nothing — the shopper's basket is fine, they simply cannot
 * add this one item. Pointing at the bundle sentence would tell a shopper their basket is broken,
 * so this class owns {@see UNAVAILABLE} and {@see NEEDS_VARIANT} and their two sentences, and
 * {@see sentenceFor()} is the only place either is written.
 *
 * The reason vocabulary is deliberately TWO constants and not a boolean, for the reason
 * `ProductComplements` itself gives for its own: a refusal that cannot say which fact it is cannot
 * be asserted by a test and cannot be explained to a shopper. "Out of stock" and "sold in several
 * options" lead to different actions — wait, versus open the product's own page.
 *
 * -------------------------------------------------------------------------------------------------
 * AN UNSELLABLE SUGGESTION IS SHOWN WITH ITS REASON — THE SAME DECISION AS A BUNDLE MEMBER'S
 * -------------------------------------------------------------------------------------------------
 *
 * `BundleBasket` §5(b) decided that a member nobody can buy is listed with its reason rather than
 * dropped, because *a shopper shown four of five items reads the fifth as never having existed*.
 * The same rule holds here and for the same reason, with one boundary that is NOT the same:
 *
 *   * **unsellable** (out of stock with no backorder permission, or sold in variants) → shown,
 *     with its sentence, and with no add control. The shopper can still open its page.
 *   * **unpublished** (`products.status != 1`) → absent entirely, and that is `forStorefront()`'s
 *     own long-standing filter rather than a decision taken here. A withdrawn product is not a
 *     product the shop is refusing to sell today; it is one the shop no longer sells, and its page
 *     404s, so a card linking to it would be worse than silence.
 */
final class ComplementSuggestions
{
    /**
     * How many suggestions the basket surfaces show.
     *
     * FOUR, and the figure is about the SURFACE rather than about the data:
     * `ProductComplements::MAX_PER_PRODUCT` is twelve, which is four rows of three on a product
     * page that exists to be browsed. The basket is a page the shopper is trying to LEAVE, and a
     * twelve-item rail between them and the checkout button is an obstacle dressed as a service.
     * A basket of ten lines could otherwise offer a hundred and twenty cards.
     */
    public const LIMIT = 4;

    /** How many basket lines are scanned for suggestions. See {@see forBasket()}. */
    public const LINES_SCANNED = 20;

    /** Out of stock, and nobody permitted ordering beyond it — `INV-004`'s default. */
    public const UNAVAILABLE = 'complement_unavailable';

    /** Sold in several options, so it has to be chosen on its own page. */
    public const NEEDS_VARIANT = 'complement_needs_variant';

    /** The whole vocabulary, so a test can assert that every reason has a sentence of its own. */
    public static function reasons(): array
    {
        return [self::UNAVAILABLE, self::NEEDS_VARIANT];
    }

    /**
     * ONE SENTENCE PER REASON, never a generic "unavailable".
     *
     * `''` for the empty reason, which is what an offerable suggestion carries — so a view can
     * print this unconditionally and get nothing for the ordinary case.
     */
    public static function sentenceFor(string $reason): string
    {
        if ($reason === self::UNAVAILABLE) {
            return __('Out of stock right now, so it cannot be added.');
        }

        if ($reason === self::NEEDS_VARIANT) {
            return __('Sold in several options — open its page to choose one.');
        }

        return '';
    }

    /**
     * THE PRODUCT PAGE'S SUGGESTIONS, DECORATED WITH WHETHER EACH ONE CAN BE BOUGHT.
     *
     * The set is `ProductComplements::forStorefront()`'s, unchanged and in the merchant's order;
     * this only adds the availability triple. The grid printed cards with an "Add to cart" button
     * for an out-of-stock item before this, so the shopper learned the item was gone by clicking
     * and reading a toast — which is the same failure `SaleAvailability` was written for one
     * element higher up the same page.
     *
     * @return list<array{product: Product, offerable: bool, reason: string, message: string}>
     */
    public static function forProduct(mixed $store, mixed $product): array
    {
        $storeId = self::identifier($store->id ?? $store);
        $productId = self::identifier($product->id ?? $product);

        if ($storeId === null || $productId === null) {
            return [];
        }

        $countsStock = SaleAvailability::storeCountsStock($store);
        $out = [];

        foreach (ProductComplements::forStorefront($storeId, $productId) as $suggestion) {
            $out[] = self::decorate($suggestion, $countsStock);
        }

        return $out;
    }

    /**
     * THE BASKET'S AND THE CHECKOUT SUMMARY'S SUGGESTIONS.
     *
     * `$lines` is the basket slice the view already holds (`$response->data->product_list`), so
     * this costs no second basket read and cannot disagree with what is on the screen. The rules,
     * each of which is a product decision rather than an implementation detail:
     *
     *   * **the merchant's order is kept** — the scan walks the basket in its own order and each
     *     line's complements in `position` order, so the first suggestion is the first one the
     *     merchant chose for the first thing in the basket;
     *   * **nothing already in the basket is suggested.** Suggesting what the shopper is holding
     *     reads as a shop that is not paying attention, and it would also put a second line of the
     *     same product beside the first;
     *   * **no duplicates**, when two basket lines share a complement. The first wins, so the
     *     `because` names the first line it goes with;
     *   * **bounded in both directions** — at most {@see LINES_SCANNED} lines are scanned and at
     *     most `$limit` suggestions are returned, so a very large basket cannot turn this into a
     *     query storm or a wall of cards;
     *   * **`because` carries the basket line's own name**, so the rail can say *"goes with your
     *     Blue mug"* rather than asserting a bare relationship. The name comes from the SLICE, not
     *     from the catalogue: the slice's name is the one the shopper can see on the same screen,
     *     and for a delisted product it is `CartProductSnapshot`'s recorded name, which is the only
     *     name left.
     *
     * @param  iterable<int|string, mixed>  $lines
     * @return list<array{product: Product, offerable: bool, reason: string, message: string, because: string}>
     */
    public static function forBasket(mixed $store, iterable $lines, int $limit = self::LIMIT): array
    {
        $storeId = self::identifier($store->id ?? $store);

        if ($storeId === null || $limit < 1) {
            return [];
        }

        $held = [];
        $scan = [];

        foreach ($lines as $line) {
            $productId = self::identifier(self::field($line, 'product_id'));

            if ($productId === null) {
                continue;
            }

            $held[$productId] = true;

            if (count($scan) < self::LINES_SCANNED && ! isset($scan[$productId])) {
                $name = self::field($line, 'name');
                $scan[$productId] = is_string($name) ? trim($name) : '';
            }
        }

        if ($scan === []) {
            return [];
        }

        $countsStock = SaleAvailability::storeCountsStock($store);
        $out = [];
        $seen = [];

        foreach ($scan as $basketProductId => $basketProductName) {
            foreach (ProductComplements::forStorefront($storeId, $basketProductId) as $suggestion) {
                $id = self::identifier($suggestion->id);

                if ($id === null || isset($held[$id]) || isset($seen[$id])) {
                    continue;
                }

                $seen[$id] = true;

                $out[] = self::decorate($suggestion, $countsStock) + ['because' => $basketProductName];

                if (count($out) >= $limit) {
                    return $out;
                }
            }
        }

        return $out;
    }

    /**
     * ONE SUGGESTION'S AVAILABILITY, FROM THE ONE CLASS THAT DECIDES IT.
     *
     * `SaleAvailability::forRow()` is asked rather than `products.stock_status` compared, because
     * that class already holds the two compatibility clauses that stop sales when they are got
     * wrong — a store that does not manage stock, and a product that does not track it — plus
     * `INV-009`'s clamp and `INV-006`'s explicit backorder permission. A suggested item the
     * merchant HAS permitted beyond stock is offerable, and saying otherwise here would refuse a
     * sale the engine allows.
     *
     * The variant question is asked FIRST and separately: `forRow()`'s own docblock forbids asking
     * it about a `variant_product = 1` parent at all, because the parent's `product_stock` is not
     * the sellable figure. Such an item cannot be added from a one-click control in any case —
     * `product_cartlist()` refuses a variant product with no variant chosen — so the honest answer
     * is "open its page", which is what its sentence says.
     *
     * @return array{product: Product, offerable: bool, reason: string, message: string}
     */
    private static function decorate(Product $suggestion, bool $countsStock): array
    {
        if ((int) ($suggestion->variant_product ?? 0) === 1) {
            return self::entry($suggestion, false, self::NEEDS_VARIANT);
        }

        $availability = SaleAvailability::forRow($suggestion, $countsStock);

        return $availability['sellable']
            ? self::entry($suggestion, true, '')
            : self::entry($suggestion, false, self::UNAVAILABLE);
    }

    /** @return array{product: Product, offerable: bool, reason: string, message: string} */
    private static function entry(Product $product, bool $offerable, string $reason): array
    {
        return [
            'product' => $product,
            'offerable' => $offerable,
            'reason' => $reason,
            'message' => self::sentenceFor($reason),
        ];
    }

    /**
     * A positive row id, or null.
     *
     * `filter_var` and not `is_numeric()`: `is_numeric('5.9')` is true and MySQL coerces it to row
     * 5, and `is_numeric('5abc')` is false while MySQL coerces THAT to row 5 too. The same parser
     * `ProductComplements::id()` and `ProductBundle::identifier()` use, so the three cannot
     * disagree about which strings name a row.
     */
    private static function identifier(mixed $value): ?int
    {
        $id = filter_var($value, FILTER_VALIDATE_INT);

        return ($id === false || $id < 1) ? null : $id;
    }

    /**
     * One field off a basket line that may be an array or an object.
     *
     * Both shapes really occur on these views: `cart-list.blade.php` is handed
     * `json_decode(json_encode(...))` OBJECTS by `CartController::cart_list_sidebar()`'s guest arm,
     * and the signed-in arm's `$response->data` is objects too, while a test driving the reader
     * directly holds arrays. Reading both is three lines; a caller remembering which is a defect
     * waiting for the other arm — the shape `GAP-241` recorded.
     */
    private static function field(mixed $line, string $key): mixed
    {
        if (is_array($line)) {
            return $line[$key] ?? null;
        }

        if (is_object($line)) {
            return $line->{$key} ?? null;
        }

        return null;
    }
}
