<?php

namespace App\Support\Commerce;

use App\Models\Setting;
use App\Services\Commerce\BackorderPromises;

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
     * `INV-002`, 2026-12-06: ON THE SHELF, AND PROMISED TO SOMEBODY ELSE.
     *
     * **A DIFFERENT SENTENCE FROM {@see OUT_OF_STOCK} BECAUSE IT IS A DIFFERENT FACT.** The
     * coordinator's condition for the hold-binding ruling says so in terms: *"a unit held for
     * someone else is not 'out of stock'"*. The two are also different in what the shopper can
     * usefully do -- an empty shelf is a restock, a held unit is a hold that will lapse or be
     * released, often within days -- so {@see note()} says *may become available again* for this
     * state and nothing of the kind for the other.
     *
     * It is REPORTED ONLY WHERE THE CALLER PASSES THE FIGURE. Every pre-existing call site passes
     * none and reads exactly as it did, which keeps a catalogue listing one query per page instead
     * of one per row; the basket builders and the product page pass it because that is where a
     * shopper is about to commit.
     */
    public const HELD_FOR_OTHERS = 'held_for_others';

    /**
     * `INV-006` CLAUSE (i), 2026-12-12: THE KEY A CART/ORDER LINE CARRIES THE PROMISED DATE UNDER.
     *
     * `Api\ApiController::place_order()` and the gateway return handlers write `orders.product_json`
     * from the cart `product_list` verbatim, so a key written on the cart line by the two basket
     * readers is already on every order line placed afterwards — the same end-to-end path
     * `availability` / `availability_note` and the bundle key use. {@see lineBackorderPromise()} is
     * the reader; the cart readers are the writers. ONE symbol so the writer, the preserver in
     * {@see \App\Models\Order::order_detail()} and the reader cannot drift apart.
     */
    public const PROMISED_KEY = 'availability_promised';

    /**
     * THE SHOPPER-FACING STATE FOR ONE ROW.
     *
     * @param  mixed  $row          a Product, a ProductVariant, or anything carrying the columns
     * @param  bool   $storeCounts  the store's `stock_management` setting — see {@see storeCountsStock()}
     * @param  bool   $isVariant    read `stock` rather than `product_stock`
     * @param  ?int   $bindingHeld  `INV-002`: units on this line that will REFUSE a sale in this
     *                              store, from {@see \App\Services\StockHolds::bindingHeldFor()}
     *                              or one entry of {@see \App\Services\StockHolds::bindingHeldAcross()}.
     *                              `null` means *do not ask*, which is what every call site did
     *                              before 2026-12-06 and what a per-row listing still does.
     * @param  ?string  $promisedDate  `INV-006` (i): the store's promised restock date for THIS
     *                              product, from {@see BackorderPromises::promisedDateFor()} or one
     *                              entry of {@see BackorderPromises::promises()}. Caller-resolved for
     *                              the same reason `$bindingHeld` is — a `settings` lookup per row of
     *                              a catalogue listing is not affordable, so a listing passes `null`
     *                              and stays one query per page. **IT IS INFORMATION, NEVER A
     *                              PERMISSION:** it is surfaced ONLY in the {@see BACKORDER} result
     *                              (a sale the merchant has already permitted) and changes no `state`,
     *                              no `sellable` flag and no figure. A null / malformed value is
     *                              simply no date — `INV-006` clause (iii).
     * @return array{state: string, available: int, sellable: bool, counted: bool, promised: ?string}
     */
    public static function forRow(
        mixed $row,
        bool $storeCounts,
        bool $isVariant = false,
        ?int $bindingHeld = null,
        ?string $promisedDate = null
    ): array {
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
         * THE HELD FIGURE IS THE CALLER'S TO SUPPLY, AND THIS PARAGRAPH USED TO SAY IT COULD NOT
         * EXIST. Until 2026-12-06 `NO_HOLDS` was passed here unconditionally, with the reason
         * written out: the sale gate read the stock column and nothing else, so subtracting a held
         * unit would have told a shopper a product was out of stock *while the gate still accepted
         * their order* -- the page disagreeing with the thing that actually decides. **That reason
         * expired when the coordinator ruled that a hold binds**: the gate's conditional `UPDATE`
         * now carries `StockHolds`' own predicate, so for a store whose policy binds, the page
         * agreeing with the gate means subtracting exactly that figure.
         *
         * `null` STILL MEANS *DO NOT ASK*, AND IT IS STILL THE DEFAULT, for the second reason the
         * old paragraph gave and which has not expired: this method is called once per row of every
         * catalogue listing, and a ledger query per row on a storefront page is not affordable. A
         * caller that is about to take a commitment -- the product page, the basket, the checkout
         * summary -- passes the figure; `StockHolds::bindingHeldAcross()` exists so that a basket
         * can do it in one query for the whole page.
         *
         * STILL ONE SUBTRACTION. `InventoryQuantities::availableUnits()` is the only place it
         * happens, for the merchant's «المتاحة» and for this.
         */
        $held = $bindingHeld === null
            ? InventoryQuantities::NO_HOLDS
            : max(InventoryQuantities::NO_HOLDS, $bindingHeld);

        $available = InventoryQuantities::availableUnits($recorded, $held);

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
        if (BackorderPolicy::permitsOversell($row)) {
            /* `INV-006` (i): the promised date rides ONLY on the backorder result, and it is
               canonicalised here so a surface can never render a malformed stored value — clause
               (iii). The date decides nothing; `sellable` is true because the merchant permitted the
               sale, date or no date. */
            return self::result(self::BACKORDER, 0, true, true, BackorderPromises::canonicalDate($promisedDate));
        }

        /*
         * `INV-002` — THE SHELF IS NOT EMPTY, THE UNITS ARE SPOKEN FOR, AND THE SHOPPER IS TOLD
         * WHICH. Asked AFTER the backorder arm on purpose: a product whose merchant has explicitly
         * permitted ordering beyond stock is not refused by a hold either
         * (`ProductStockService`'s binding predicate sits inside the same `if` as the stock guard,
         * so one oversell vocabulary decides both), and labelling such a row "held" would describe
         * a refusal that will not happen.
         */
        if ($held > InventoryQuantities::NO_HOLDS && $recorded > 0) {
            return self::result(self::HELD_FOR_OTHERS, 0, false, true);
        }

        return self::result(self::OUT_OF_STOCK, $available, false, true);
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
     * @param  ?string  $promisedDate  `INV-006` (i): the PARENT product's promised date. A promise
     *                              is keyed on the product, not the variant — {@see BackorderPromises}
     *                              stores `productId => date` — so a variant line carries its
     *                              parent's promise. See {@see forRow()} for why it is caller-resolved
     *                              and why it is information rather than a permission.
     * @return array{state: string, available: int, sellable: bool, counted: bool, promised: ?string}
     */
    public static function forCartLine(
        mixed $product,
        mixed $variant,
        bool $storeCounts,
        ?int $bindingHeld = null,
        ?string $promisedDate = null
    ): array {
        return $variant === null || $variant === false
            ? self::forRow($product, $storeCounts, false, $bindingHeld, $promisedDate)
            : self::forRow($variant, $storeCounts, true, $bindingHeld, $promisedDate);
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
     * `INV-006` — THE DATE A PERMITTED BACKORDER IS PROMISED FOR, AS A SHOPPER SENTENCE.
     * ═══════════════════════════════════════════════════════════════════════════════════════════
     *
     * This is the shopper-facing half of the promised date. `BackorderPromises` built the merchant
     * half — a store default and a per-product promised date, stored in one `settings` document per
     * store — and its own docblock reserved reaching the shopper for Phase 03's storefront tree,
     * which is where this method is read. The product page, the basket and the checkout summary call
     * it; a catalogue listing does not, so no extra query is paid per row of a long page.
     *
     * A DATE IS INFORMATION ABOUT AN ALREADY-PERMITTED SALE, NEVER A PERMISSION. The whole decision
     * about whether a shop may sell beyond stock stays `BackorderPolicy::permitsOversell()`, read
     * through {@see forRow()}; this method refuses to say anything unless the state it is handed is
     * {@see BACKORDER}, so a promised date can NEVER appear on an {@see OUT_OF_STOCK},
     * {@see IN_STOCK} or {@see HELD_FOR_OTHERS} line — not on a line the shop will refuse, and not on
     * one that needs no promise. The gate is HERE, in one place, so no call site can accidentally
     * print a date on a line that is not a permitted backorder.
     *
     * THE STALE AND PAST DATES ARE ALREADY GONE. `BackorderPromises::promisedDateFor()` and
     * `promises()` drop a past or malformed date ON READ, so the value reaching here is a future day
     * in `Y-m-d`; this method adds no second clamp and makes no second decision — it formats and
     * words, nothing more.
     *
     * FORMATTED WITH AN EXPLICIT PATTERN, not `Utility::dateFormat()`, and the difference is
     * load-bearing. `dateFormat()` honours the per-store `site_date_format` setting and answers `''`
     * when a store has none — which is every store created before that setting existed — so using it
     * would HIDE the date on a backordered line for those stores. A promised date a shopper is told
     * about must always read, so the pattern is fixed (`j F Y`) and only the LOCALE varies.
     * `Utility::formatMomentForLocale()` is the one locale-aware formatter (`P2.5-PKG-M`): Carbon's
     * `translatedFormat()` gives the Levantine Arabic month and a byte-identical English one, with
     * Latin digits in both — so the day and year read identically in either language and only the
     * month name is translated, which is exactly what every other date in this bilingual panel does.
     */
    public static function promisedArrivalNote(string $state, ?string $date): string
    {
        if ($state !== self::BACKORDER || $date === null || $date === '') {
            return '';
        }

        $formatted = \App\Models\Utility::formatMomentForLocale($date, 'j F Y');

        if ($formatted === '') {
            return '';
        }

        return __('Expected to arrive by :date.', ['date' => $formatted]);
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
            self::HELD_FOR_OTHERS => __('Reserved for other orders'),
            default => __('In Stock'),
        };
    }

    /** The sentence under the label, or an empty string where none is needed. */
    public static function note(string $state): string
    {
        return match ($state) {
            self::BACKORDER => __('This item is not in stock right now. You can still order it and we will send it as soon as it arrives.'),
            self::OUT_OF_STOCK => __('This item is not available to order at the moment.'),
            /* A SHOPPER SENTENCE, NOT A STOCK FACT. It says what is true (the units exist, they
               are spoken for), what the shopper can do (come back), and nothing about who holds
               them or for what -- another customer's order is not this shopper's business, and
               naming it would leak one customer's activity to another. */
            self::HELD_FOR_OTHERS => __('The last of these is being kept for orders that were placed earlier. Please check again soon — reservations are released if they are not collected.'),
            default => '',
        };
    }

    /**
     * THE «متى» OF A BACKORDER, IN ONE PLACE — `INV-006` (i).
     *
     * `INV-006`'s «صريح» asks a permitted backorder to say not only THAT a shopper is waiting
     * ({@see note()}) but WHEN. The wording lives here, with the states' own wording, so the
     * shopper's product page, the basket, the checkout summary and the merchant's order screen print
     * one sentence and the Arabic key sits with its siblings. The date rides into the string as a
     * `:date` placeholder, exactly as the merchant inventory screen's own promise line does.
     *
     * EMPTY FOR NO DATE OR A MALFORMED ONE, so a caller can print it unconditionally and a backorder
     * with no promise simply shows no second sentence — `INV-006` clause (iii). Canonicalised, so a
     * stray value can never be rendered.
     */
    public static function orderLinePromisedArrivalNote(?string $promisedDate): string
    {
        $date = BackorderPromises::canonicalDate($promisedDate);

        return $date === null ? '' : __('Expected to arrive around :date.', ['date' => $date]);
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
     * THE DATE A STORED BACKORDER LINE WAS PROMISED FOR — `INV-006` (i), the order-record side.
     *
     * The cart readers write {@see PROMISED_KEY} onto a backorder line, and `place_order()` copies
     * `product_json` verbatim, so a line placed after this feature carries the date the store
     * promised AT THE SALE. This answers it back for the merchant's order screen and the packing
     * documents, so the packer and the customer-service agent read the date that was committed to,
     * frozen at purchase, rather than today's — which may have moved.
     *
     * ONLY FOR A LINE THAT WAS A BACKORDER, and only a strict `Y-m-d`. A date recorded against a
     * line that was in stock is not a promise; a legacy line has no key and answers null; a
     * malformed value answers null — all three are "the record does not say", never an error.
     * `INV-006` clause (iii).
     *
     * @param  mixed  $line  one entry of a decoded `orders.product_json`
     */
    public static function lineBackorderPromise(mixed $line): ?string
    {
        if ($line instanceof \stdClass) {
            $line = (array) $line;
        }

        if (! is_array($line) || ! self::lineWasBackorder($line)) {
            return null;
        }

        return BackorderPromises::canonicalDate($line[self::PROMISED_KEY] ?? null);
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
     * @return array{state: string, available: int, sellable: bool, counted: bool, promised: ?string}
     */
    private static function result(string $state, int $available, bool $sellable, bool $counted, ?string $promised = null): array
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
            /* `INV-006` (i): the promised restock date, present ONLY on a BACKORDER result and null
               everywhere else. A caller writes the {@see PROMISED_KEY} onto its line from this. */
            'promised' => $promised,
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

    private static function attribute(mixed $row, string $key): mixed
    {
        if (is_array($row)) {
            return $row[$key] ?? null;
        }

        return is_object($row) ? ($row->{$key} ?? null) : null;
    }
}
