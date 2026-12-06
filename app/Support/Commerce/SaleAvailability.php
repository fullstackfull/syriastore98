<?php

namespace App\Support\Commerce;

use App\Models\Product;
use App\Models\Setting;
use App\Services\Commerce\HoldBindingPreference;
use App\Services\StockHolds;

/**
 * `INV-004` / `INV-006` / `INV-009` AT THE POINT OF SALE — WHAT THE SHOPPER MUST BE TOLD.
 * =================================================================================================
 *
 * Plan text, verbatim from `docs/development/master-plan/MASTER-PRODUCT-PLAN-v1.0-WITH-AMENDMENTS.md`
 * §04-B:
 *
 *     INV-004  منع البيع فوق المتاح افتراضياً.          prevent selling above available BY DEFAULT
 *     INV-006  الطلب المسبق الاختياري والصريح.          optional and EXPLICIT pre-order
 *     INV-009  عدم اعتبار المخزون السالب متاحاً للبيع الفوري.
 *
 * -------------------------------------------------------------------------------------------------
 * WHY IT EXISTS: THE ENGINE DECIDED AND THE SHOP DID NOT SAY
 * -------------------------------------------------------------------------------------------------
 *
 * The owner's `J74` of 2026-12-02 inverted the oversell default, and `BackorderPolicy` and
 * `PaymentController::assertStockAvailable()` carry it: a product with no explicit permission is
 * refused beyond its stock. But `front_end/pages/product-detail.blade.php` decided its label on
 *
 *     @if ($product->track_stock == 0 && $product->stock_status == 'out_of_stock')
 *
 * so **every product that counts its stock printed "In Stock"** — at 0, and at −3. The shopper was
 * invited to buy and met the refusal at checkout as `{status: 0}`; and a product whose merchant HAD
 * given explicit permission looked exactly like one on the shelf, so `INV-006`'s *explicit* was
 * built for the merchant (`BackorderPolicy`, `J58`) and never for the shopper.
 *
 * **THIS CLASS DECIDES THE WORDS AND NOTHING ELSE.** It asks `BackorderPolicy::permitsOversell()`
 * for the permission and {@see InventoryQuantities::availableUnits()} for `INV-009`'s clamp, so
 * there is no second oversell vocabulary and no second clamp. It cannot refuse an order, change a
 * price or move a column: the gate stays `PaymentController::assertStockAvailable()` plus the
 * conditional `UPDATE ... WHERE product_stock >= ?`, and this reports what they will do.
 *
 * -------------------------------------------------------------------------------------------------
 * BACKORDER, NOT "PRE-ORDER" — the word is the owner's `J58`, not a preference
 * -------------------------------------------------------------------------------------------------
 *
 * *"Pre-order and ordinary backorder are independent explicit permissions. Enabling one must not
 * enable the other."* `products.stock_order_status` is the BACKORDER permission; the vendored
 * `PreOrder` module's release-date feature lives on its own store-level tables and the oversell
 * decider reads none of its signals. `PHASE-04-J58-PREORDER-BACKORDER-INDEPENDENCE.md` records that
 * the Arabic product form had translated the backorder hint with the pre-order word and that it was
 * corrected to «الطلبات الخلفية». The storefront strings use that same vocabulary, so the shop
 * cannot re-introduce the conflation `J58` removed from the admin.
 *
 * -------------------------------------------------------------------------------------------------
 * TWO COMPATIBILITY CLAUSES, AND EITHER ONE GOT WRONG STOPS SALES
 * -------------------------------------------------------------------------------------------------
 *
 *   1. **A STORE THAT DOES NOT MANAGE STOCK.** `PaymentController::assertCartAvailable()` returns
 *      early unless the store's `stock_management` setting is `'on'`, so for such a store NOTHING is
 *      refused and "In Stock" is the only truthful answer. The flag is a PARAMETER here rather than
 *      a lookup inside the predicate, so the one place it is read is {@see storeCountsStock()} and a
 *      caller rendering many rows reads the setting once.
 *   2. **A PRODUCT THAT DOES NOT TRACK STOCK.** `track_stock = 0` is the merchant saying *do not
 *      count this product's units*. Its availability is `stock_status`, never `product_stock` —
 *      `Cart`'s two builders, six sites in `Api\ApiController` and `StorefrontSeo::availabilityFor()`
 *      all read that pair — so applying a stock comparison would stop every sale of every untracked
 *      product. That is the same clause `BackorderPolicy::permitsOversell()` carries for the engine.
 *      It is asked FIRST, because `permitsOversell()` answers TRUE for such a row (by that very
 *      clause) and a backorder label on a service with no units would be nonsense.
 *
 * -------------------------------------------------------------------------------------------------
 * A VARIANT ROW IS A DIFFERENT COLUMN, AND A VARIANT PRODUCT'S PARENT IS NOT ITS FIGURE
 * -------------------------------------------------------------------------------------------------
 *
 * `product_variants` declares `stock` and `stock_order_status` and **no `track_stock`** — measured
 * in its migration, and the reason `BackorderPolicy` uses an `is_numeric()` presence test rather
 * than `== 0`. `$isVariant` picks the column; a variant always counts stock.
 *
 * And for a product whose `variant_product = 1`, the PARENT's `product_stock` is not the sellable
 * figure at all. The caller must not ask this class about such a parent — `front-theme.js` already
 * rewrites `.stock_status` from the price endpoint once a variant is chosen, and deciding the
 * server-rendered label from the parent column would mislabel every variant product whose parent
 * reads 0 while its variants hold stock. The view asks only for a simple product, and
 * `ShopperIsToldWhatTheyAreBuyingTest::test_a_variant_product_is_unchanged` pins that boundary.
 */
final class SaleAvailability
{
    /** Units are on the shelf, or the shop does not count them. */
    public const IN_STOCK = 'in_stock';

    /**
     * Not here, but the merchant has given EXPLICIT permission to order it — `INV-006`.
     *
     * Named `BACKORDER` and not `PRE_ORDER`, by the owner's `J58`: see the class docblock.
     */
    public const BACKORDER = 'backorder';

    /** Not here, and nobody permitted ordering beyond stock — `INV-004`'s default, `INV-009`. */
    public const OUT_OF_STOCK = 'out_of_stock';

    /**
     * THE SHOPPER-FACING STATE FOR ONE ROW.
     *
     * @param  mixed  $row          a Product, a ProductVariant, or anything carrying the columns
     * @param  bool   $storeCounts  the store's `stock_management` setting — see {@see storeCountsStock()}
     * @param  bool   $isVariant    read `stock` rather than `product_stock`
     * @return array{state: string, available: int, sellable: bool, counted: bool}
     */
    public static function forRow(mixed $row, bool $storeCounts, bool $isVariant = false, mixed $owner = null): array
    {
        /*
         * CLAUSE 1 — the store does not manage stock, so nothing refuses anything and the page must
         * not refuse either. Asked before everything, because no column's value can change the
         * answer for such a store.
         */
        if (! $storeCounts) {
            return self::result(self::IN_STOCK, 0, true, false);
        }

        /* CLAUSE 2 — an untracked product's availability is `stock_status`, and never the column it
           does not maintain. A variant has no `track_stock`, so it is never untracked. */
        if (! $isVariant && ! self::rowCountsStock($row)) {
            $out = (string) (self::attribute($row, 'stock_status') ?? '') === 'out_of_stock';

            return self::result($out ? self::OUT_OF_STOCK : self::IN_STOCK, 0, ! $out, false);
        }

        $recorded = (int) (self::attribute($row, $isVariant ? 'stock' : 'product_stock') ?? 0);

        /*
         * `INV-009`'s clamp, from the ONE place it lives, so a negative can never read as a
         * quantity available for immediate sale.
         *
         * ------------------------------------------------------------------------------------
         * THIS PASSED `NO_HOLDS` UNTIL `D-05`, AND THE OLD ARGUMENT IS WORTH KEEPING BECAUSE IT
         * WAS RIGHT AND IS NOW BACKWARDS.
         *
         * It read: *"a held unit is not yet sold, so subtracting it here would tell a shopper a
         * product is out of stock while the gate still accepted their order -- the page
         * disagreeing with the thing that actually decides."* Correct, word for word, while the
         * gate read the stock column alone. `docs/development/AUTONOMOUS-DECISIONS-2026-12-06.md`
         * `D-05` rules that a reservation BINDS the sale gate, per store, so the gate now subtracts
         * binding holds -- and the SAME argument, unchanged, now requires this method to subtract
         * them too. Leaving `NO_HOLDS` here would produce exactly the disagreement that sentence
         * warns about, with the sides swapped: the page says *in stock*, the shopper reaches
         * checkout, and the gate refuses with no explanation anywhere.
         *
         * **THE RULE THAT DID NOT CHANGE IS THE ONE THAT MATTERS: THIS METHOD ANSWERS FOR THE
         * GATE.** It subtracts what the gate subtracts, which is why the figure comes from the same
         * store policy and the same ledger predicate rather than from a second reading of either.
         * `StockHoldLedgerTest` asserts the agreement in BOTH directions -- a store whose policy
         * binds and a store whose policy does not -- so neither side can move alone.
         *
         * THE SECOND HALF OF THE OLD ARGUMENT WAS A PERFORMANCE ONE AND IT WAS MEASURED RATHER
         * THAN INHERITED: *"it would also add a ledger query to every row of every listing, where
         * this method is called per row."* There is no such listing. `forRow()` and
         * `forCartLine()` together have FOUR callers in the whole tree -- the product DETAIL page
         * (one row), `Cart::cart_list()` and `Api\ApiController::cart_list()` (per basket line) and
         * `InventoryQuantities`' own doc reference. A basket is a handful of lines, not a
         * catalogue. Had a listing existed, the fix would have been
         * `StockHolds::heldAcross()` once per page rather than `NO_HOLDS` on every row, because a
         * figure is not made correct by being cheap.
         *
         * The merchant's «المتاحة» -- what is free to COMMIT to somebody else -- remains
         * `InventoryQuantities::forProduct()`, and it still subtracts EVERY hold rather than only
         * the binding ones: a merchant asking what they may promise must not be offered units they
         * have already promised, whatever their sale gate does about it. Two questions, two
         * subtractions, and this is the one that answers for the gate.
         */
        $available = InventoryQuantities::availableUnits(
            $recorded,
            self::bindingHeld($row, $isVariant, $owner)
        );

        if ($available > 0) {
            return self::result(self::IN_STOCK, $available, true, true);
        }

        /*
         * `INV-004` vs `INV-006`: the default refuses and an EXPLICIT permission is the exception.
         * `BackorderPolicy::permitsOversell()` owns the whole decision and its four answers — a
         * second literal here would be a second vocabulary for the column that decides whether a
         * shop can oversell, and the owner's `J74` is what inverted its default.
         *
         * The untracked arm of that method is unreachable from here: clause 2 above has already
         * returned for such a row, and a variant has no `track_stock` column to be 0.
         */
        return BackorderPolicy::permitsOversell($row)
            ? self::result(self::BACKORDER, 0, true, true)
            : self::result(self::OUT_OF_STOCK, $available, false, true);
    }

    /**
     * ONE BASKET LINE'S STATE, FROM THE ROW THAT REALLY SELLS IT.
     *
     * `INV-006`'s «صريح» is not satisfied by the product page alone. A shopper reaches checkout from
     * a saved basket, a wishlist, a shared link or a price-drop email, and the merchant may have set
     * the backorder permission (or sold the last unit) after the line went in. If the cart and the
     * checkout summary say nothing, the shopper is told at the product page and then never again —
     * and the one place they commit money is the one place they were not told.
     *
     * **THE VARIANT ROW DECIDES WHENEVER THERE IS ONE, AND PASSING THE PARENT WOULD BE WRONG IN THE
     * DIRECTION THAT STOPS SALES.** For a product whose `variant_product = 1` the parent's
     * `product_stock` is not the sellable figure at all — `ProductStockService` debits
     * `product_variants.stock` and sources from a `variant_id`-keyed warehouse row — and a variant
     * product's parent commonly reads 0 while its variants hold stock. Keying the label on the
     * parent would print "Out of Stock" on a line the shop will happily sell.
     *
     * ROWS, NOT IDS. Both callers have already looked the two rows up, under the predicates their
     * own tenancy arguments rest on (`Cart::cart_list_cookie()` and `Api\ApiController::cart_list()`
     * each resolve them at the top of their line loop and DROP the line when either is missing). A
     * signature taking ids would invite a second, unpredicated lookup inside a label helper.
     *
     * @param  mixed  $product  the line's product row
     * @param  mixed  $variant  the line's variant row, or null for a simple line
     * @return array{state: string, available: int, sellable: bool, counted: bool}
     */
    public static function forCartLine(mixed $product, mixed $variant, bool $storeCounts): array
    {
        /* THE PRODUCT IS HANDED DOWN AS THE VARIANT'S OWNER, and it is not a convenience.
           `product_variants.store_id` is `->nullable()` and only the merchant product form fills
           it, so a variant row cannot be asked which store it belongs to -- the answer has to come
           from its parent, exactly as `StockHolds::lockedTarget()` and `StocktakeController::line()`
           establish it. This caller already holds that parent, so passing it costs nothing and
           saves `forRow()` a query it would otherwise have to run per basket line. */
        return $variant === null || $variant === false
            ? self::forRow($product, $storeCounts)
            : self::forRow($variant, $storeCounts, true, $product);
    }

    /**
     * DOES THIS STORE MANAGE STOCK AT ALL?
     *
     * The same predicate `PaymentController::stockManagementIsOn()` applies — that private method is
     * the pre-existing one and is not touched here, because it sits inside the order path and a
     * label change has no business editing a money controller. The two must answer the same
     * question, and the thing that holds them together is behaviour rather than a shared symbol:
     * `ShopperIsToldWhatTheyAreBuyingTest` drives a store with the setting absent over HTTP and
     * asserts the page sells at zero stock, which is only true if both read it the same way.
     *
     * A STORE-SHAPED ARGUMENT RATHER THAN AN ID, so a caller cannot pass a number it received from
     * a request: the store on a storefront page comes from `getStore($slug)` and is the route's own.
     *
     * @param  mixed  $store
     */
    public static function storeCountsStock(mixed $store): bool
    {
        $storeId = (int) (self::attribute($store, 'id') ?? 0);

        if ($storeId <= 0) {
            return false;
        }

        return Setting::where('store_id', $storeId)
            ->where('name', 'stock_management')
            ->value('value') === 'on';
    }

    /**
     * THE LABEL, translated, for a state.
     *
     * `__()` here rather than in the view so the three states have one wording wherever they are
     * printed, and so the Arabic keys are in one place. The backorder wording deliberately says
     * what the shopper is agreeing to — *available to order*, not *in stock* — which is `INV-006`'s
     * «صريح».
     */
    public static function label(string $state): string
    {
        return match ($state) {
            self::BACKORDER => __('Available to order'),
            self::OUT_OF_STOCK => __('Out of Stock'),
            default => __('In Stock'),
        };
    }

    /** The sentence under the label, or an empty string where none is needed. */
    public static function note(string $state): string
    {
        return match ($state) {
            self::BACKORDER => __('This item is not in stock right now. You can still order it and we will send it as soon as it arrives.'),
            self::OUT_OF_STOCK => __('This item is not available to order at the moment.'),
            default => '',
        };
    }

    /**
     * WAS THIS STORED ORDER LINE SOLD BEYOND AVAILABLE STOCK? — `INV-006`, the third place
     * «صريح» has to hold.
     *
     * BACKORDER, NOT PRE-ORDER: see {@see self::backorderLineLabel()} for why the two words are
     * not interchangeable here and for the draft that got it wrong.
     *
     * `Api\ApiController::place_order()` writes `orders.product_json` from
     * `$cartlist['product_list']` verbatim, so the `availability` key the basket slice added is
     * already on every line of every order placed since. This is the reader, and it exists as ONE
     * method because three surfaces ask the question — the order detail table, the picking and
     * packing list, and `PackingSlip` which builds that list's rows — and a literal `'backorder'`
     * written in a Blade would be a second vocabulary for the column that decides whether a shop
     * may oversell. The class that owns the word answers the question.
     *
     * A MISSING KEY IS NOT A `false` THAT MEANS "IN STOCK" — IT MEANS THE RECORD DOES NOT SAY, AND
     * BOTH ANSWER THE SAME WAY HERE ON PURPOSE. `orders.product_json` is historical data: every
     * order placed before the basket slice has no `availability` key at all, and reading that as a
     * claim about how the line was sold would put a statement on an old order that nobody
     * recorded. The surfaces print nothing for both, which is never false; what they must never do
     * is print "in stock" for a line whose availability was never written down.
     *
     * EXACTLY ONE WORD MARKS. An unrecognised value — a typo, a word from a future release — is
     * not a backorder, for the same reason `BackorderPolicy` exists: the opposite default is how
     * `mustNotOversell()` came to permit everything that was not one exact literal.
     *
     * @param  mixed  $line  one entry of a decoded `orders.product_json`
     */
    public static function lineWasBackorder(mixed $line): bool
    {
        if ($line instanceof \stdClass) {
            $line = (array) $line;
        }

        if (! is_array($line)) {
            return false;
        }

        $recorded = $line['availability'] ?? null;

        return is_string($recorded) && $recorded === self::BACKORDER;
    }

    /**
     * THE MERCHANT-FACING WORDING FOR SUCH A LINE, and it is not the shopper's.
     *
     * {@see self::label()} says *Available to order*, which is what a shopper is agreeing to. A
     * merchant and their packer need the operational fact instead: this unit was sold beyond
     * available stock, so it is not on the shelf and its absence is not a stock error. Two
     * audiences, two sentences, one state.
     *
     * ═══════════════════════════════════════════════════════════════════════════════════════════
     * «BACKORDER» AND NEVER «PRE-ORDER», AND THE FIRST DRAFT OF THIS METHOD GOT IT WRONG.
     * ═══════════════════════════════════════════════════════════════════════════════════════════
     *
     * It returned `__('Pre-order')`, which is wrong TWICE over, and the class docblock above had
     * already said why:
     *
     *   1. The owner's `J58` — *"Pre-order and ordinary backorder are independent explicit
     *      permissions. Enabling one must not enable the other."* This state comes from
     *      `products.stock_order_status`, which is the BACKORDER permission; the vendored
     *      `PreOrder` module's release-date feature lives on its own store-level tables and the
     *      oversell decider reads none of its signals. `J58` corrected exactly this conflation in
     *      the Arabic product form, and a draft of this method put it straight back.
     *
     *   2. **`Pre Order` ALREADY NAMES SOMETHING ELSE IN THIS PANEL.** `orders.order_status = 8`
     *      is "Pre Order", an ORDER TYPE: it has its own Kanban group (`order/kanban.blade.php`),
     *      its own merchant filter (`order/partials/filters.blade.php`), its own storefront filter
     *      (`front_end/pages/order.blade.php`), a row on the customer screen, and
     *      `order/partials/preview.blade.php` renders it as
     *      `<x-ss.status-badge tone="info" :label="__('Pre-order')" />`.
     *
     *      MEASURED, BECAUSE THE FIRST VERSION OF THIS PARAGRAPH OVERSTATED IT: that badge is on
     *      the order LIST's preview drawer, not on the order detail page, so the two never appear
     *      together and there is no layout collision. The vocabulary collision is the real one and
     *      is worse for being spread out — a merchant who filters a list by "Pre Order" and then
     *      opens an order whose LINE says "Pre-order" is reading two different facts under one
     *      word, with no screen showing both to make the difference visible.
     *
     * THE TONE IS `info` ON BOTH SURFACES and says nothing on its own: the picking list is
     * routinely printed in black and white, so the word has to carry the meaning there anyway.
     */
    public static function backorderLineLabel(): string
    {
        return __('Backorder');
    }

    /** The sentence beside that badge on the merchant's own screens. */
    public static function backorderLineNote(): string
    {
        return __('Sold beyond available stock, so it is not on the shelf.');
    }

    // ---------------------------------------------------------------------------------------------

    /**
     * @return array{state: string, available: int, sellable: bool, counted: bool}
     */
    private static function result(string $state, int $available, bool $sellable, bool $counted): array
    {
        return [
            'state' => $state,
            'available' => $available,
            /* Whether the SHOP will accept an order for one unit. The view uses this and not the
               state, so a future fourth state cannot silently remove an add-to-cart button. */
            'sellable' => $sellable,
            /* False where the figure is simply not maintained, so a caller can say so instead of
               printing a zero that means nothing. */
            'counted' => $counted,
        ];
    }

    /**
     * Is this row's stock counted?
     *
     * `is_numeric()` and not `== 0`, for the reason `BackorderPolicy` records: an Eloquent model
     * answers `null` for an absent attribute and `(int) null === 0`, so a loose test would read a
     * row with no such column as untracked.
     */
    private static function rowCountsStock(mixed $row): bool
    {
        $raw = self::attribute($row, 'track_stock');

        return ! (is_numeric($raw) && (int) $raw === 0);
    }

    /**
     * `D-05` — THE BINDING HELD UNITS THE SALE GATE WILL SUBTRACT FROM THIS ROW.
     *
     * Zero whenever the gate would subtract nothing: no ledger, a store that binds no holder type,
     * a line with no live holds, or a row whose store cannot be established. **THE LAST OF THOSE IS
     * FAIL-OPEN AND IT MATCHES THE GATE DELIBERATELY** -- `ProductStockService::bindingHolds()`
     * returns `null` in the same case and keeps the pre-`D-05` predicate, so a row with no readable
     * tenant is sellable and labelled sellable. The two agreeing is the property; a page that
     * refused where the gate accepts would be the same defect as the reverse.
     *
     * THE STORE COMES FROM THE ROW, OR FROM ITS PARENT PRODUCT FOR A VARIANT, AND NEVER FROM
     * `getCurrentStore()`. This runs on a storefront page and in a cart, where the principal is a
     * `Customer` on the `customers` guard: `getCurrentStore()` reads the DEFAULT guard, so it is
     * null for a shopper and -- for one who also holds a panel login, which registration being open
     * makes ordinary -- it answers for THAT MERCHANT'S store. That is the measured trap in
     * `CLAUDE.md` section 1 and the reason this method takes a row rather than an id.
     *
     * @param  mixed  $owner  the parent Product when `$row` is a variant; null otherwise
     */
    private static function bindingHeld(mixed $row, bool $isVariant, mixed $owner): int
    {
        $productId = $isVariant
            ? (int) (self::attribute($row, 'product_id') ?? 0)
            : (int) (self::attribute($row, 'id') ?? 0);

        if ($productId < 1) {
            return 0;
        }

        $storeId = $isVariant
            ? (int) (self::attribute($owner, 'store_id')
                ?? Product::query()->whereKey($productId)->value('store_id')
                ?? 0)
            : (int) (self::attribute($row, 'store_id') ?? 0);

        if ($storeId < 1) {
            return 0;
        }

        return StockHolds::bindingHeldFor(
            $storeId,
            $productId,
            $isVariant ? (int) (self::attribute($row, 'id') ?? 0) : StockHolds::NO_VARIANT,
            HoldBindingPreference::bindingTypesFor($storeId)
        );
    }

    private static function attribute(mixed $row, string $key): mixed
    {
        if (is_array($row)) {
            return $row[$key] ?? null;
        }

        return is_object($row) ? ($row->{$key} ?? null) : null;
    }
}
