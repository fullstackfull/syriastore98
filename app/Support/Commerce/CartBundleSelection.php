<?php

namespace App\Support\Commerce;

use Illuminate\Support\Facades\Schema;

/**
 * OWNER DIRECTIVE `J62` / `PRD-005` CLAUSE (ii) — THE SHOPPER'S BUNDLE SELECTION, AS IT RIDES ALONG
 * WITH THE BASKET LINES IT PRODUCED. THE ONLY PLACE `carts.bundle_selection` IS WRITTEN OR READ.
 * =================================================================================================
 *
 * The directive, verbatim: *"Immediately complete the remaining PRD-005 functionality, including
 * the shopper-facing flexible selector and its actual checkout integration. Use the existing
 * ProductBundle architecture and refusalForSelection contract, including storefront themes, cart
 * behaviour, pricing, inventory and order integration."*
 *
 * -------------------------------------------------------------------------------------------------
 * THE SHAPE DECISION THAT EVERYTHING ELSE FOLLOWS FROM — AND IT IS THE ONE `J62` ALREADY MADE
 * -------------------------------------------------------------------------------------------------
 *
 * {@see \App\Support\Commerce\ProductBundle}'s docblock, finding 3:
 *
 * > *"**A bundle as one cart line.** `carts` has no bundle grouping column, and the engine prices
 * > LINES. A bundle is therefore a set of separately-discounted lines, which is also why nothing
 * > here writes a cart row."*
 *
 * So a shopper's bundle is bought as **its member lines**, each one an ordinary `carts` row of an
 * ordinary product. That is not a shortcut, it is the only shape that keeps the ruling's bold
 * sentence true:
 *
 *   * **PRICING** — the lines are in the basket, so
 *     `ProductPricingRule::productPricingApply()` prices them exactly as it prices every other
 *     line, driven by the `conditions` document `ProductBundle::engineConditions()` emits. Nothing
 *     in this feature multiplies, sums or discounts a price. A bundle-shaped single line would have
 *     needed a price of its own, computed somewhere, which is the second engine the ruling forbids.
 *   * **INVENTORY** — the member products' stock is consumed by the checkout path that already
 *     runs, `App\Http\Controllers\Concerns\AppliesCartStockChanges` and
 *     `App\Services\PaymentService`, both of which decrement through
 *     `App\Services\ProductStockService::decrementProductStock()`. This feature adds no stock
 *     write at all, so there is no second clamp and no second oversell vocabulary.
 *   * **ORDER** — `orders.product_json` is built from those same lines by
 *     `Api\ApiController::cart_list()` and `Cart::cart_list_cookie()`, so the selection reaches the
 *     order record as one additive key per line rather than through a new table.
 *
 * WHAT THIS COLUMN ADDS IS THEREFORE ONLY **THE GROUPING AND THE INTENT**: which lines came from
 * which bundle, what the shopper chose, and which product was the bundle they chose it on. Without
 * it the member lines are indistinguishable from loose adds, which is precisely why the basket
 * could not show a bundle, could not remove one, and could not re-validate one.
 *
 * -------------------------------------------------------------------------------------------------
 * THE STORED DOCUMENT
 * -------------------------------------------------------------------------------------------------
 *
 *     {"parent":10,"group":"a1b2c3d4e5f6a7b8","kind":"flexible","selection":{"21":2,"22":1}}
 *
 *   `parent`     the product the bundle is defined ON — the product page the shopper was reading.
 *   `group`      16 lowercase hex characters from `random_bytes()`, shared by every line of ONE
 *                add. It is what makes two "choose any three" adds in one basket two bundles
 *                rather than one impossible merge.
 *   `kind`       `fixed` or `flexible`, so the basket can say which it is without re-reading the
 *                definition (which the merchant may since have changed — see below).
 *   `selection`  the whole selection, product id => quantity, **repeated on every line of the
 *                group**.
 *
 * THE REPETITION IS DELIBERATE AND IT IS THE REASON RE-VALIDATION CAN WORK. A group's lines are
 * removable one at a time by the ordinary basket controls, which this feature does not change and
 * must not: so the surviving lines have to carry what the bundle WAS, or a basket holding two of a
 * three-member bundle is indistinguishable from a two-member bundle that was always valid.
 * `App\Services\Commerce\BundleBasket::groupsFor()` compares the stored intent with the rows that
 * are actually there and names the difference.
 *
 * -------------------------------------------------------------------------------------------------
 * ABSENT-SAFE, WHICH IS WHAT MAKES A DEVELOPMENT-AND-TEST-ONLY MIGRATION HONEST
 * -------------------------------------------------------------------------------------------------
 *
 * The same posture as `App\Support\Commerce\CartProductSnapshot` and `ORD-008`: the migration is
 * promoted into the normal development and test sequence and **production execution is not
 * authorised**. {@see available()} asks the LIVE schema and every entry point checks it first, so
 * with the column absent {@see forWrite()} returns `[]`, {@see on()} returns `[]`, the selector
 * refuses before it writes anything, and a production storefront behaves exactly as it did before
 * this feature existed. `ShopperBundleSelectorTest::test_the_selector_refuses_when_the_column_is_absent`
 * drops the column and drives it, rather than asserting that in prose.
 *
 * -------------------------------------------------------------------------------------------------
 * NOT IN `Cart::$fillable`, FOR `GAP-299`'s REASON
 * -------------------------------------------------------------------------------------------------
 *
 * `Cart::addtocart_cookie()` is a dead writer that takes `product_id` from a client cookie with no
 * gate at all and persists through `Cart::create($cart_item)`. Keeping this column out of
 * `$fillable` means it cannot be set that way — not by that writer, not by a vendored module writer
 * of the same shape, and not by a posted key. The only site that may set it is
 * `App\Services\Commerce\BundleBasket::add()`, after its own store-scoped product resolution and
 * after `ProductBundle::refusalForSelection()` has returned `''`, and a census asserts that file
 * set in both directions.
 *
 * -------------------------------------------------------------------------------------------------
 * EVERY VALUE IS RE-PARSED ON THE WAY OUT. NOTHING TRUSTS WHAT IS IN THE COLUMN.
 * -------------------------------------------------------------------------------------------------
 *
 * {@see on()} validates the decoded document as strictly as {@see forWrite()} validates the one it
 * writes, and answers `[]` for anything that does not match. That is not belt-and-braces: a basket
 * row outlives the code that wrote it, the column is nullable so every pre-feature row reads NULL,
 * and a malformed document must render as "an ordinary line" rather than as a PHP notice inside a
 * `<td>` or a crash on a money path. `filter_var(..., FILTER_VALIDATE_INT)` and not `is_numeric()`,
 * which `.claude/skills/store-syria-laravel-tenancy` §4 records: `is_numeric` accepts `'5.9'` and
 * rejects `'5abc'`, while MySQL coerces `'5abc'` to row 5 in a `WHERE id = ?` comparison.
 *
 * THERE IS NO TENANT PREDICATE HERE AND THAT IS AN INVARIANT RATHER THAN AN OMISSION — the same
 * argument `CartProductSnapshot::nameOn()` records. A value can only have been written by
 * {@see forWrite()} through `BundleBasket::add()`, which resolved every product id against the
 * route's own store first; and the rows are selected by a store-predicated query on both the
 * signed-in and the guest arm. A row written by anything else carries NULL.
 */
final class CartBundleSelection
{
    /** The column on `carts`. Named in several files; decided in this one. */
    public const COLUMN = 'bundle_selection';

    /**
     * The group token's length in hex characters.
     *
     * 16 characters is 8 bytes from `random_bytes()`. It is NOT a security boundary — a basket row
     * is reached by the basket's own identity (the `customers` session or the `cart` cookie) and
     * never by this token, and every door that takes a token re-derives the basket from the
     * principal. It is an identifier, and it is random rather than sequential only so that two
     * adds in the same second cannot collide.
     */
    public const GROUP_LENGTH = 16;

    private static ?bool $available = null;

    /**
     * Is the column there?
     *
     * Memoised per process because it is asked once per basket read and once per line rendered, and
     * `Schema::hasColumn()` is a real query. {@see forget()} exists for the one caller that changes
     * the answer mid-process — a test that drops the column to drive the production shape.
     */
    public static function available(): bool
    {
        if (self::$available === null) {
            self::$available = Schema::hasColumn('carts', self::COLUMN);
        }

        return self::$available;
    }

    /** Drop the memoised answer. For tests that change the schema mid-process. */
    public static function forget(): void
    {
        self::$available = null;
    }

    /** A fresh group token. */
    public static function newGroup(): string
    {
        return bin2hex(random_bytes(intdiv(self::GROUP_LENGTH, 2)));
    }

    /**
     * What a bundle-aware cart writer should set on the row, as `[column => value]` — or `[]`.
     *
     * The caller SPREADS the result rather than assigning a property, so an absent column cannot
     * reach a `save()`:
     *
     *     foreach (CartBundleSelection::forWrite($parentId, $kind, $selection, $group) as $c => $v) {
     *         $cart->{$c} = $v;
     *     }
     *
     * Returns `[]` — the caller sets nothing and the line is an ordinary line — when the column is
     * absent, the parent is not a positive identifier, the kind is not one of the two, the group is
     * not the exact shape {@see newGroup()} produces, or the selection does not parse to a non-empty
     * map of positive id => positive quantity.
     *
     * @param  array<int|string, int|string>  $selection  product id => quantity
     * @return array<string, string>
     */
    public static function forWrite(mixed $parentId, mixed $kind, array $selection, mixed $group): array
    {
        if (! self::available()) {
            return [];
        }

        $parent = self::identifier($parentId);
        $selectionMap = self::selectionMap($selection);

        if ($parent === null || $selectionMap === [] || ! self::isKind($kind) || ! self::isGroup($group)) {
            return [];
        }

        /*
         * `JSON_UNESCAPED_UNICODE` is deliberately NOT passed and `JSON_THROW_ON_ERROR` is: every
         * value in the document is an integer or a validated ASCII token, so there is nothing to
         * escape and nothing a locale can change — and if `json_encode` ever fails on this input
         * something is wrong that must not be written as the string `"false"`.
         */
        return [self::COLUMN => json_encode([
            'parent' => $parent,
            'group' => (string) $group,
            'kind' => (string) $kind,
            'selection' => self::stringKeyed($selectionMap),
        ], JSON_THROW_ON_ERROR)];
    }

    /**
     * The bundle document on a cart row, or `[]`.
     *
     * `[]` and not null, so every consumer's `!== []` / `empty()` test reads the same way and a
     * view never branches on a type.
     *
     * @param  object|array|null  $cartRow
     * @return array{parent:int, group:string, kind:string, selection:array<int,int>}|array{}
     */
    public static function on(mixed $cartRow): array
    {
        if (! self::available()) {
            return [];
        }

        $raw = null;

        if (is_object($cartRow)) {
            $raw = $cartRow->{self::COLUMN} ?? null;
        } elseif (is_array($cartRow)) {
            $raw = $cartRow[self::COLUMN] ?? null;
        }

        return self::decode($raw);
    }

    /**
     * Parse a stored document, from wherever it was read.
     *
     * Separate from {@see on()} because an ORDER line carries the same document under its own key
     * (see `App\Support\Commerce\BundleOrderLine`), and one parser for both is what stops the two
     * surfaces disagreeing about what a valid document is.
     *
     * @return array{parent:int, group:string, kind:string, selection:array<int,int>}|array{}
     */
    public static function decode(mixed $raw): array
    {
        if (! is_string($raw) || $raw === '') {
            return [];
        }

        $decoded = json_decode($raw, true);

        if (! is_array($decoded)) {
            return [];
        }

        $parent = self::identifier($decoded['parent'] ?? null);
        $group = $decoded['group'] ?? null;
        $kind = $decoded['kind'] ?? null;
        $selection = is_array($decoded['selection'] ?? null) ? self::selectionMap($decoded['selection']) : [];

        if ($parent === null || $selection === [] || ! self::isKind($kind) || ! self::isGroup($group)) {
            return [];
        }

        return [
            'parent' => $parent,
            'group' => (string) $group,
            'kind' => (string) $kind,
            'selection' => $selection,
        ];
    }

    /**
     * The group token on a cart row, or `''`.
     *
     * The one question most callers have, and asking it through {@see on()} means a row whose
     * document is malformed answers `''` rather than a token nothing else recognises.
     */
    public static function groupOn(mixed $cartRow): string
    {
        return self::on($cartRow)['group'] ?? '';
    }

    /** Is this the shape {@see newGroup()} produces? */
    public static function isGroup(mixed $group): bool
    {
        return is_string($group)
            && strlen($group) === self::GROUP_LENGTH
            && ctype_xdigit($group)
            && strtolower($group) === $group;
    }

    /** Is this one of {@see ProductBundle}'s two kinds? */
    private static function isKind(mixed $kind): bool
    {
        return $kind === ProductBundle::FIXED || $kind === ProductBundle::FLEXIBLE;
    }

    /**
     * A selection as `product id => quantity`, strictly, with repeats summed.
     *
     * SUMMED AND NOT OVERWRITTEN, because `ProductBundle::refusalForSelection()` sums them too — a
     * posted `selection[21]=1&selection[21]=2` is three units of product 21 to the validator, and a
     * document that recorded two would describe a basket that is not the one that was checked.
     *
     * @param  array<int|string, mixed>  $selection
     * @return array<int, int>
     */
    public static function selectionMap(array $selection): array
    {
        $out = [];

        foreach ($selection as $productId => $quantity) {
            $id = self::identifier($productId);
            $want = self::identifier($quantity);

            if ($id === null || $want === null) {
                continue;
            }

            $out[$id] = ($out[$id] ?? 0) + $want;
        }

        ksort($out);

        return $out;
    }

    /**
     * A positive integer, strictly.
     *
     * `filter_var(..., FILTER_VALIDATE_INT)` and not `is_numeric()` — see the class docblock. A
     * bool is refused ahead of it, because `filter_var(true, FILTER_VALIDATE_INT)` is 1 and a
     * `true` posted as a quantity is a client defect, not one unit.
     */
    private static function identifier(mixed $value): ?int
    {
        if (is_bool($value) || $value === null) {
            return null;
        }

        $int = filter_var($value, FILTER_VALIDATE_INT);

        return ($int === false || $int < 1) ? null : $int;
    }

    /**
     * The same map with string keys.
     *
     * `json_encode` of `[21 => 2]` emits `{"21":2}` already, but of `[0 => 2, 1 => 1]` it emits
     * `[2,1]` — a LIST, which `decode()` would then read as product 0 and product 1 and refuse.
     * No valid selection has keys 0..n-1 (ids are positive and sorted), so this cannot happen
     * today; it is forced anyway, because the day a product id sequence does start at 1 with no
     * gaps the document would silently change shape.
     *
     * @param  array<int, int>  $map
     * @return array<string, int>
     */
    private static function stringKeyed(array $map): array
    {
        $out = [];

        foreach ($map as $id => $quantity) {
            $out[(string) $id] = $quantity;
        }

        return $out;
    }
}
