<?php

namespace App\Support\Commerce;

use Illuminate\Support\Facades\Schema;

/**
 * OWNER DECISION `J8` (`P04-P1-06`, `GAP-288`) — THE CART'S PRODUCT-NAME SNAPSHOT, AND THE ONLY
 * PLACE IT IS WRITTEN OR READ.
 * =================================================================================================
 *
 * The ruling, verbatim: *"Authorize an appropriate cart product-name snapshot where necessary to
 * identify delisted products. Preserve tenant isolation and authoritative checkout validation.
 * **A snapshot is not permission to purchase an unavailable product.**"*
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT IT IS FOR, IN ONE SENTENCE. `GAP-241`'s remedy is *"drop the stale line and tell the shopper
 * WHICH product went"*, and `GAP-288` recorded that the common half of it could not be delivered:
 *
 * > *"`carts` has no product-name column, so when the stale line is a **deleted product** rather
 * > than a deleted variant there is nothing left to name it with… The nameless case is the COMMON
 * > one: 'a merchant delisted a product' is precisely the scenario `GAP-241` exists for."*
 *
 * So this exists to name ONE thing: a basket line whose product row is GONE. Nothing else.
 *
 * -------------------------------------------------------------------------------------------------
 * WHY A SUPPORT CLASS AND NOT A MODEL, AND NOT AN ACCESSOR ON `Cart`.
 *
 *   * **No new model.** This adds a column to an existing table, so nothing in `app/Models/` moves
 *     and CLAUDE.md's model-caching census — whose totals are asserted against
 *     `glob('app/Models/*.php')` — is untouched. That was a design constraint and it is recorded
 *     here because the alternative (a `CartProductSnapshot` model) would have forced an edit to
 *     that paragraph for no benefit.
 *   * **Not an accessor on `Cart`.** Both the WRITE rule and the READ rule have to be the same rule
 *     in two controllers and one model method, and an accessor can only serve the read. One class
 *     is also what makes the census in `CartDelistedProductSnapshotTest` meaningful: four files may
 *     name the column, and only this one decides anything.
 *
 * -------------------------------------------------------------------------------------------------
 * ABSENT-SAFE, WHICH IS WHAT MAKES A DEVELOPMENT-AND-TEST-ONLY MIGRATION HONEST.
 *
 * The migration is promoted into the normal development and test sequence and **production
 * execution is not authorised** — the same posture as `ORD-008`. So {@see available()} asks the
 * LIVE schema and every entry point checks it first:
 *
 *   * with the column absent, {@see forWrite()} returns `[]` and the writers set nothing, so no
 *     `save()` can reference a column that is not there; and
 *   * {@see nameOn()} returns `''`, which is exactly the value the existing gate produced before
 *     this class existed, so the nameless message `GAP-281` shipped is what a production shopper
 *     still gets.
 *
 * `CartDelistedProductSnapshotTest::test_everything_still_works_with_the_column_absent` DROPS the
 * column and drives both arms, rather than asserting this in prose.
 *
 * -------------------------------------------------------------------------------------------------
 * THE WRITE RULE IS STRICTER THAN EITHER WRITER'S OWN ADMISSION RULE, DELIBERATELY.
 *
 * The two live cart writers admit a product on different tests:
 *
 *   `Api\ApiController::addtocart()`          hard `where('store_id', $store->id)`
 *   `CartController::product_cartlist()`      refuses only a PROVABLE mismatch, so a product whose
 *                                             own `store_id` is NULL is accepted
 *
 * The nullable tolerance is load-bearing for the basket itself — `products.store_id` is nullable and
 * refusing those would break a storefront rather than fix one — but a NEW field does not have to
 * inherit it. {@see forWrite()} therefore requires EQUALITY, so a store-less product's name is
 * never copied onto a store's basket and the nameless fallback is what such a line gets. That is
 * identical to today's behaviour for that line, so the stricter rule costs nothing.
 *
 * The existing name gate on a stale line (`$ssNameIsOurs`) does disclose a NULL-store product's
 * name, as a recorded accepted residual. This class does not widen that residual and does not
 * narrow it either: it is a different field, written at a different time, under its own rule.
 *
 * -------------------------------------------------------------------------------------------------
 * AND IT IS NOT BUILT ON TOP OF AN UNGATED WRITER — `GAP-299`.
 *
 * `Cart::addtocart_cookie()` is a DEAD writer that takes `product_id` from a client cookie with no
 * gate at all; driven, it wrote store B's product id and store B's price onto a store A row. It
 * persists through `Cart::create($cart_item)`, so the column is kept OUT of `Cart::$fillable` and
 * cannot be set that way — by that writer, by a vendored module writer of the same shape, or by a
 * posted key. The only two sites that may set it are the two live writers, each after its own
 * product resolution, and a census asserts the file set in both directions.
 *
 * So if that writer is ever revived, a forged cookie produces a row with no snapshot and the
 * shopper sees the nameless message. The snapshot adds nothing to that attack and reveals nothing
 * through it.
 *
 * -------------------------------------------------------------------------------------------------
 * THE BOUND AND THE CONTROL CHARACTERS.
 *
 * A product name is merchant-controlled text, and this copy of it OUTLIVES the row it came from —
 * so unlike `$product->name` it can never be re-checked against the catalogue. It is therefore
 * normalised where it is WRITTEN: control characters (`\p{C}`, which includes NUL and the
 * bidirectional marks Flysystem refuses outright) are removed, whitespace is collapsed, and the
 * result is cut to {@see MAX_LENGTH} characters.
 *
 * THIS IS NOT AN OUTPUT FILTER AND MUST NOT BE READ AS ONE. The value is printed through the same
 * sinks the live product name already uses — `unavailable_message`, and a JSON key a storefront
 * script reads — and those sinks escape, or fail to escape, exactly as they did before. P1-SEC-79
 * is the standing reminder that a sanitizer at one site says nothing about the others.
 */
final class CartProductSnapshot
{
    /** The column on `carts`. Named in four files; decided in one. */
    public const COLUMN = 'product_name_snapshot';

    /**
     * The stored length bound, in CHARACTERS.
     *
     * 191 and not 255: the column is `VARCHAR(191)`, which is the length this project's own
     * utf8mb4 indexes are built for, and `mb_substr()` cuts by character so a multi-byte Arabic
     * name is never cut mid-codepoint. `products.name` is longer, so a long name is TRUNCATED here
     * — a truncated name still identifies the line, which is the whole job.
     */
    public const MAX_LENGTH = 191;

    private static ?bool $available = null;

    /**
     * Is the column there?
     *
     * Memoised per process because it is asked once per cart write and once per stale line, and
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

    /**
     * What a cart writer should set on the row, as `[column => value]` — or `[]`.
     *
     * Returns `[]`, so the caller sets NOTHING, when any of these holds:
     *
     *   * the column is absent (production, until an owner authorises the migration there);
     *   * the product is missing, or its name is empty after normalisation;
     *   * the product's own `store_id` is not EXACTLY the store the row is being written for —
     *     including a NULL `store_id`, for the reason in the class docblock.
     *
     * The caller spreads the result rather than assigning a property, so an absent column cannot
     * reach a `save()`:
     *
     *     foreach (CartProductSnapshot::forWrite($product, $store->id) as $column => $value) {
     *         $cart->{$column} = $value;
     *     }
     *
     * @param  object|null  $product  the resolved product — the writer's own lookup, never request input
     * @return array<string, string>
     */
    public static function forWrite(mixed $product, mixed $storeId): array
    {
        if (! self::available()) {
            return [];
        }

        if (! is_object($product)) {
            return [];
        }

        $productStore = $product->store_id ?? null;

        if ($productStore === null || $storeId === null) {
            return [];
        }

        if (! is_numeric($productStore) || ! is_numeric($storeId)) {
            return [];
        }

        if ((int) $productStore !== (int) $storeId) {
            return [];
        }

        $name = self::normalise($product->name ?? null);

        return $name === '' ? [] : [self::COLUMN => $name];
    }

    /**
     * The snapshotted name on a cart row, or `''`.
     *
     * `''` and not null, because that is the value the stale-line gate already produces for a line
     * it cannot name — so every consumer's existing `$name !== ''` filter keeps working unchanged.
     *
     * NO STORE PREDICATE HERE, AND THE REASON IS AN INVARIANT RATHER THAN AN OMISSION: the value
     * can only have been written by {@see forWrite()}, which required the product and the row to
     * share a store, and the row itself is selected by a store-scoped query on both arms. A row
     * written by anything else carries NULL. The census in `CartDelistedProductSnapshotTest`
     * asserts that file set in both directions, so a third writer cannot appear quietly.
     *
     * @param  object|array|null  $cartRow
     */
    public static function nameOn(mixed $cartRow): string
    {
        if (! self::available()) {
            return '';
        }

        $value = null;

        if (is_object($cartRow)) {
            $value = $cartRow->{self::COLUMN} ?? null;
        } elseif (is_array($cartRow)) {
            $value = $cartRow[self::COLUMN] ?? null;
        }

        return self::normalise($value);
    }

    /**
     * Control characters out, whitespace collapsed, cut to {@see MAX_LENGTH} characters.
     *
     * `preg_replace` with the `u` modifier returns NULL on invalid UTF-8 rather than throwing, so
     * the result is cast and an invalid name degrades to `''` — the nameless fallback — instead of
     * putting raw bytes into a message.
     */
    private static function normalise(mixed $value): string
    {
        if (! is_string($value)) {
            return '';
        }

        $clean = (string) preg_replace('~\p{C}~u', '', $value);
        $clean = (string) preg_replace('~\s+~u', ' ', $clean);
        $clean = trim($clean);

        return mb_substr($clean, 0, self::MAX_LENGTH);
    }
}
