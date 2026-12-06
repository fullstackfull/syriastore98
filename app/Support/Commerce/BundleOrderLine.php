<?php

namespace App\Support\Commerce;

/**
 * OWNER DIRECTIVE `J62` / `PRD-005` CLAUSE (ii) — WHICH MEMBERS AND QUANTITIES WERE BOUGHT, READ
 * BACK OFF AN ORDER'S OWN LINES. THE ONLY PLACE AN ORDER LINE'S BUNDLE KEY IS INTERPRETED.
 * =================================================================================================
 *
 * The directive: *"the placed order must record which members and quantities were bought, and the
 * order detail screens (merchant and shopper) must show them."*
 *
 * -------------------------------------------------------------------------------------------------
 * NOTHING WAS ADDED TO ANY ORDER WRITER, AND THAT IS THE POINT
 * -------------------------------------------------------------------------------------------------
 *
 * `orders.product_json` is `json_encode()` of the basket slice the two cart readers build
 * (`Api\ApiController::cart_list()` and `Cart::cart_list_cookie()`), copied verbatim by
 * `PaymentController`, `Api\ApiController::place_order()` and the seven gateway return handlers —
 * **nine near-copies of the same checkout block**. Both readers now write one additive `bundle` key
 * per line, so every order placed afterwards records the grouping and the selection with no change
 * to any of the nine. `INV-006` is the precedent and says it outright: *"`place_order()` writes
 * product_json from the cart list verbatim, so the basket slice's `availability` key is already on
 * every line of every order placed since and nothing read it"*. This class is the reading half, so
 * the same thing does not happen twice.
 *
 * -------------------------------------------------------------------------------------------------
 * THE NAMES COME FROM THE ORDER'S OWN SIBLING LINES, NEVER FROM THE CATALOGUE
 * -------------------------------------------------------------------------------------------------
 *
 * The stored document holds product IDS and quantities, not names — it is a selection, not a
 * receipt. {@see describe()} therefore builds each member's name from the OTHER LINES OF THE SAME
 * ORDER that carry the same group token, because every one of them already has a `name` key that
 * the cart reader copied at checkout time.
 *
 * TWO REASONS, AND THE SECOND IS A MEASURED SECURITY ONE:
 *
 *   1. **An order is a record of what was bought**, including products the merchant has since
 *      deleted or renamed. `resources/views/order/view.blade.php` records why its own line prints
 *      text rather than a link — *"a line item is a record of what was ordered, including products
 *      that have since been deleted, so there is nothing it can reliably link to"*. Resolving a
 *      name from `products` now would print today's catalogue over last month's receipt.
 *   2. **A catalogue lookup from an order line is the shape of a real cross-tenant read.** The
 *      same view records it: `Product::where('id', $item['product_id'])` *"returned whichever
 *      product held that id… Measured: store A's order naming store B's product id rendered store
 *      B's file path"*. `product_json` is written at checkout from the cart, and S19 established
 *      that a cart can carry a foreign product id. So this class issues **no query at all** — it
 *      reads the array it was handed, and a test asserts that over its source.
 *
 * A member whose sibling line is missing from the order (a line refunded away, an order built
 * before this key existed) is named by its id rather than dropped: *"2 × item #21"* is a worse
 * sentence than a name and a much better one than silence.
 *
 * -------------------------------------------------------------------------------------------------
 * ABSENT-SAFE IN THREE DIRECTIONS
 * -------------------------------------------------------------------------------------------------
 *
 * {@see on()} answers `[]` for: a line with no `bundle` key (every order placed before this
 * feature), a line whose value does not parse (the strictness is
 * `CartBundleSelection::decode()`'s, so the cart and the order cannot disagree about what a valid
 * document is), and a `carts.bundle_selection` column that does not exist (the column's absence is
 * why the key would be `[]` in the first place, and `decode()` is asked before `available()` here
 * on purpose — see {@see on()}).
 */
final class BundleOrderLine
{
    /** The key the two cart readers write on each basket line, and therefore on each order line. */
    public const KEY = 'bundle';

    /**
     * The bundle document on ONE order line, or `[]`.
     *
     * The stored value is an ARRAY here and a JSON STRING on a `carts` row, because `product_json`
     * is encoded and decoded as a whole — so this re-encodes an array before handing it to the one
     * parser. A second parser that understood arrays directly is the hazard this avoids: the cart
     * and the order would then disagree about which documents are valid, and a bundle would be
     * shown on one screen and not the other.
     *
     * `CartBundleSelection::available()` IS DELIBERATELY NOT ASKED. An order line's document was
     * written when the column existed; dropping the column later does not unwrite history, and a
     * receipt that stops naming what was bought because of a schema change would be a worse answer
     * than one that keeps naming it. The cart-side reader asks, because there a missing column
     * means there is nothing to read.
     *
     * @param  array<string, mixed>|object  $line
     * @return array{parent:int, group:string, kind:string, selection:array<int,int>}|array{}
     */
    public static function on(mixed $line): array
    {
        $value = null;

        if (is_array($line)) {
            $value = $line[self::KEY] ?? null;
        } elseif (is_object($line)) {
            $value = $line->{self::KEY} ?? null;
        }

        if (is_array($value)) {
            $value = json_encode($value);
        }

        return CartBundleSelection::decode(is_string($value) ? $value : null);
    }

    /** The group token on one order line, or `''`. */
    public static function groupOn(mixed $line): string
    {
        return self::on($line)['group'] ?? '';
    }

    /** Was this line bought as part of a bundle? */
    public static function isBundleLine(mixed $line): bool
    {
        return self::on($line) !== [];
    }

    /**
     * WHAT WAS BOUGHT, as `['kind' => 'flexible', 'members' => [['name' => '…', 'qty' => 2], …]]`
     * — or `[]` for a line that is not part of a bundle.
     *
     * `$allLines` is the order's own decoded `product_json`. See the class docblock for why the
     * names come from there and from nowhere else.
     *
     * THE QUANTITIES ARE THE ONES THAT WERE BOUGHT, NOT THE ONES THAT WERE CHOSEN, and those two
     * can differ: a shopper may change a line's quantity in the basket with the ordinary stepper
     * after adding the bundle. The order has to record what was bought, so the sibling lines' `qty`
     * wins over the stored selection — which is also why the stored selection is still read: it is
     * what supplies the kind and the parent, and it is what the basket's own re-validation compares
     * the rows against (`BundleBasket::groupsFor()`).
     *
     * @param  array<string, mixed>|object  $line
     * @param  iterable<int|string, mixed>  $allLines
     * @return array{kind:string, parent:int, group:string, members:list<array{name:string, qty:int, product_id:int}>}|array{}
     */
    public static function describe(mixed $line, iterable $allLines): array
    {
        $document = self::on($line);

        if ($document === []) {
            return [];
        }

        $group = $document['group'];
        $bought = [];
        $names = [];

        foreach ($allLines as $sibling) {
            if (self::groupOn($sibling) !== $group) {
                continue;
            }

            $productId = filter_var(self::field($sibling, 'product_id'), FILTER_VALIDATE_INT);

            if ($productId === false || $productId < 1) {
                continue;
            }

            /*
             * `qty` IS THE STOREFRONT KEY AND `quantity` IS THE POS ONE. Both order-detail views
             * branch on `$order['paymnet_type'] == 'POS'` to choose between them, so both are read
             * here rather than making this class's answer depend on which writer produced the line.
             * A POS sale cannot carry a bundle today — `PosController` builds its own `product_json`
             * and never reads a basket — so this is defensive rather than live, and it is cheaper
             * than a sentence explaining why only one key is read.
             */
            $quantity = filter_var(self::field($sibling, 'qty'), FILTER_VALIDATE_INT);

            if ($quantity === false || $quantity < 1) {
                $quantity = filter_var(self::field($sibling, 'quantity'), FILTER_VALIDATE_INT);
            }

            if ($quantity === false || $quantity < 1) {
                continue;
            }

            $bought[$productId] = ($bought[$productId] ?? 0) + $quantity;
            $name = self::field($sibling, 'name');

            if (is_string($name) && trim($name) !== '') {
                $names[$productId] = trim($name);
            }
        }

        $members = [];

        /*
         * WALKED IN THE SELECTION'S OWN ORDER, with anything bought that the selection does not
         * name appended. The selection is the merchant-and-shopper statement of what the bundle IS,
         * so it decides the order the members are read in; a line that is in the group but not in
         * the selection is still shown, because dropping it would under-report what was bought.
         */
        foreach ($document['selection'] as $productId => $chosen) {
            if (! isset($bought[$productId])) {
                continue;
            }

            $members[] = [
                'product_id' => $productId,
                'qty' => $bought[$productId],
                'name' => $names[$productId] ?? '',
            ];

            unset($bought[$productId]);
        }

        foreach ($bought as $productId => $quantity) {
            $members[] = [
                'product_id' => $productId,
                'qty' => $quantity,
                'name' => $names[$productId] ?? '',
            ];
        }

        return [
            'kind' => $document['kind'],
            'parent' => $document['parent'],
            'group' => $group,
            'members' => $members,
        ];
    }

    /**
     * ONE SENTENCE NAMING THE MEMBERS AND QUANTITIES, translated — or `''`.
     *
     * The two order-detail views print this under the line's own name, which is where a reader
     * looks to answer *"what did this line belong to?"*. A member with no recorded name is written
     * as `item #<id>` rather than omitted; see the class docblock.
     *
     * @param  array<string, mixed>|object  $line
     * @param  iterable<int|string, mixed>  $allLines
     */
    public static function sentence(mixed $line, iterable $allLines): string
    {
        $described = self::describe($line, $allLines);

        if ($described === []) {
            return '';
        }

        $parts = [];

        foreach ($described['members'] as $member) {
            $name = $member['name'] !== ''
                ? $member['name']
                : __('item #:id', ['id' => $member['product_id']]);

            $parts[] = __(':count × :name', ['count' => $member['qty'], 'name' => $name]);
        }

        if ($parts === []) {
            return '';
        }

        /*
         * `implode(', ')` AND NOT A LOCALISED LIST JOIN. Arabic uses the same comma glyph position
         * under `dir="rtl"` -- the browser's bidirectional algorithm places the separators, not the
         * string -- and an Arabic comma (`،`) would be the right refinement but is not available
         * through `__()` without a key per list length. The sentence frame IS translated, which is
         * the part that carries the meaning.
         */
        return __('Part of a bundle: :items', ['items' => implode(', ', $parts)]);
    }

    /** The short label for the badge beside the sentence. */
    public static function label(string $kind): string
    {
        return $kind === ProductBundle::FLEXIBLE ? __('Bundle choice') : __('Bundle');
    }

    /**
     * One field off a line that may be an array or an object.
     *
     * Both shapes really occur: `order/view.blade.php` iterates decoded arrays while
     * `front_end/pages/order-detail.blade.php`'s `$order['product']` is also an array, and
     * `Utility::GetValueByName`-style callers hand objects around. Reading both is two lines; a
     * caller remembering which is a defect waiting for the other screen.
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
