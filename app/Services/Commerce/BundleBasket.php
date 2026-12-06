<?php

namespace App\Services\Commerce;

use App\Models\Cart;
use App\Models\Product;
use App\Support\Commerce\BundleRefusalMessages;
use App\Support\Commerce\CartBundleSelection;
use App\Support\Commerce\CartProductSnapshot;
use App\Support\Commerce\ProductBundle;
use App\Support\Commerce\SaleAvailability;

/**
 * OWNER DIRECTIVE `J62` / `PRD-005` CLAUSE (ii) — THE SHOPPER'S SIDE OF A BUNDLE: WHAT THE SELECTOR
 * MAY OFFER, WHAT THE DOOR WILL ACCEPT, WHAT THE BASKET SHOWS, AND WHAT THE ORDER RECORDS.
 * =================================================================================================
 *
 * The directive, verbatim: *"Immediately complete the remaining PRD-005 functionality, including
 * the shopper-facing flexible selector and its actual checkout integration. Use the existing
 * ProductBundle architecture and refusalForSelection contract, including storefront themes, cart
 * behaviour, pricing, inventory and order integration."*
 *
 * -------------------------------------------------------------------------------------------------
 * 1. THE FOUR THINGS THIS CLASS DOES **NOT** DO, EACH FOR A STATED REASON
 * -------------------------------------------------------------------------------------------------
 *
 * **IT DOES NOT VALIDATE A SELECTION.** {@see refusalForAdd()} calls
 * `ProductBundle::refusalForSelection()` and returns what it says. There is no second rule about
 * minima, maxima or eligibility anywhere below — a `select_min` compared in two places is a
 * `select_min` that will eventually be compared differently, and the shopper would then be told
 * one thing while the server did another. The checks this class adds are about things the
 * definition cannot know: whether the product rows still exist in this store, whether they are
 * sellable, and whether the column that carries the grouping is there.
 *
 * **IT DOES NOT PRICE ANYTHING.** The ruling's bold sentence is *"Do not create a second pricing
 * engine"*. A bundle's lines are ordinary `carts` rows, so
 * `ProductPricingRule::productPricingApply()` prices them when the basket is read — driven by the
 * `conditions` document `ProductBundle::engineConditions()` emits for the rule the merchant named.
 * The only figure {@see add()} writes to `carts.price` is `final_price * qty`, byte-for-byte what
 * `CartController::product_cartlist()` writes for a loose add of the same product, and **both cart
 * readers recompute it anyway** (`Api\ApiController::cart_list()` and `Cart::cart_list_cookie()`
 * each call `Product::ProductPrice()` and ignore the stored column). So the column is written for
 * consistency with its neighbours and nothing in the money path reads it.
 *
 * **IT DOES NOT TOUCH STOCK.** The member products' stock is consumed by the checkout path that
 * already runs — `App\Http\Controllers\Concerns\AppliesCartStockChanges` and
 * `App\Services\PaymentService`, both of which decrement through
 * `App\Services\ProductStockService::decrementProductStock()`, which is `Product::query()->…
 * decrement()` and therefore flushes the model cache (`CLAUDE.md`'s measured pair: `Model::query()`
 * returns the caching package's `CachedBuilder` and invalidates on its own writes, `DB::table()`
 * does not). Because a bundle IS its member lines, that happens with no change to any stock writer:
 * there is no second clamp, no second oversell vocabulary, and no bundle-shaped line for a stock
 * loop to fail to recognise. {@see refusalForAdd()} asks `SaleAvailability` whether each member is
 * sellable, which is a READ and the same read the product page makes.
 *
 * **IT DOES NOT WRITE AN ORDER.** `orders.product_json` is built from the basket by the two cart
 * readers, so the selection reaches the order as one additive key per line (see
 * `App\Support\Commerce\BundleOrderLine`). No order writer changes, which matters more here than
 * usual: there are nine near-copies of the storefront checkout block and a change to one of them
 * would have to be a change to all nine.
 *
 * -------------------------------------------------------------------------------------------------
 * 2. TENANCY — THREE PREDICATES, NONE OF THEM FROM THE REQUEST
 * -------------------------------------------------------------------------------------------------
 *
 * Every method takes `$storeId` from its caller, and the caller is a storefront handler that
 * resolved it with `getStore($slug)` — the ROUTE's store. Never `getCurrentStore()`, which reads
 * the default `web` guard: null for a shopper, and for a shopper who also holds a panel login it
 * answers for *that merchant's* store (`CLAUDE.md` §1; P1-SEC-71 stored ticket edits in a folder no
 * store's id is part of).
 *
 *   1. **Every product a selection names is resolved with an explicit `products.store_id`
 *      predicate.** `Product` registers `StoreScope` and is **not** in `config/tenancy.php`'s
 *      `scoped_models`, so the scope adds NO predicate for ANY principal — that was the S19 stock
 *      drain, and `Product::find($id)` reaches every tenant's catalogue. {@see memberRows()} names
 *      the column.
 *   2. **The definition is read for this store only**, through
 *      `ProductBundleDefinitions::forProduct($storeId, …)`, which names `settings.store_id`.
 *   3. **Every basket query names `carts.store_id`** and keys the basket on the PRINCIPAL — the
 *      `customers`-guard id, or the guest's own `cart` cookie through
 *      `Cart::forGuestCookie()`/`forCustomer()`, both of which refuse an identifier that is not of
 *      the right shape rather than matching every row (P1-SEC-23 / P1-SEC-24). `Cart` IS in
 *      `scoped_models`, and that is not relied on: `null_tenant => 'open'` means the scope adds
 *      nothing for an anonymous guest, which is the mistake `CLAUDE.md` names outright.
 *
 * A GROUP TOKEN IS NOT AN AUTHORISATION. {@see remove()} takes one from the request — it has to,
 * since it is the only thing that names a bundle — and it is used **only as a filter inside the
 * basket the principal already owns**. The rows are selected by principal and store first; the
 * token narrows that set and can never widen it. So a forged token deletes nothing, and a token
 * belonging to another shopper's basket matches no row of this one.
 *
 * -------------------------------------------------------------------------------------------------
 * 3. WHY A BUNDLE'S LINES ARE ITS OWN ROWS AND NEVER MERGED INTO A LOOSE LINE
 * -------------------------------------------------------------------------------------------------
 *
 * `CartController::product_cartlist()` finds an existing row by `(customer, product, variant,
 * store)` and ADDS the quantity to it. If a bundle member reused that path, a shopper holding one
 * loose unit of product 21 who then added a bundle containing two of product 21 would end up with
 * ONE row of three units carrying a bundle document — and that row describes neither the loose
 * purchase nor the bundle. Both would be wrong, and the bundle would be un-removable without
 * destroying the loose line.
 *
 * So {@see add()} writes the group's own rows and merges only **within the same group token**,
 * which is re-adding the identical bundle. A second add of the same bundle gets a NEW token and
 * therefore its own rows, because "two of this bundle" and "one bundle with doubled quantities" are
 * different things and only the shopper knows which they meant.
 *
 * MULTIPLE ROWS FOR ONE PRODUCT IN ONE BASKET ARE NOT NEW. `product_cartlist()` already produces
 * them for the `SizeGuideline` module (its lookup includes `size_data`), and both cart readers
 * iterate rows rather than grouping by product. Nothing downstream assumes one row per product.
 *
 * -------------------------------------------------------------------------------------------------
 * 4. RE-VALIDATION ON THE WAY TO CHECKOUT, AND HOW STRONG IT IS
 * -------------------------------------------------------------------------------------------------
 *
 * The directive asks for the selection to *"be re-validated on the way to checkout (a definition
 * can change after the line was added)"*. {@see groupsFor()} does that: for every group in the
 * basket it re-reads the definition, rebuilds the selection **from the rows that are actually
 * there** rather than from the stored intent, and asks `refusalForSelection()` again. The reasons
 * it can add are the two the engine cannot state — the definition is gone
 * (`BundleRefusalMessages::DEFINITION_WITHDRAWN`) or the parent product is
 * (`…::PARENT_GONE`).
 *
 * **IT INFORMS AND OFFERS A REMEDY; IT DOES NOT BLOCK THE ORDER, AND THAT IS A DECISION WITH A
 * REASON.** A group that no longer qualifies is not a money defect: the engine evaluates the
 * basket's contents against the rule's conditions at read time, so a basket that stopped qualifying
 * simply stops being discounted and the shopper pays each line's ordinary price. Blocking would
 * mean editing the nine near-copies of the checkout block to refuse a basket the money path prices
 * correctly — a large change to the payment surface in exchange for refusing a sale that is
 * arithmetically fine. So the cart page and the checkout summary carry a per-group notice with the
 * reason's own sentence and a one-click "remove this bundle", and the shopper decides. The residual
 * is stated in `docs/development/phase-4/PHASE-04-J62-PRODUCT-BUNDLES.md` §8 rather than left to be
 * found.
 *
 * -------------------------------------------------------------------------------------------------
 * 5. TWO BUSINESS-RULE DEFAULTS DECIDED HERE, UNDER THIS LANE'S AUTHORITY
 * -------------------------------------------------------------------------------------------------
 *
 * **(a) A BUNDLE MEMBER MUST BE A NON-VARIANT PRODUCT.** The merchant's composer
 * (`ProductBundleDefinitionController::definitionFrom()`) collects a `product_id` and quantities and
 * no variant, so a definition **cannot express** which variant of a variant product is in the
 * bundle — and `product_cartlist()` refuses a variant product with no variant chosen
 * (*"Please Select a variant in a product."*). A member that is a variant product is therefore
 * un-addable by construction, not by this rule. The rule makes that legible: such a member is
 * reported `unavailable` by {@see offer()} so the selector can show it greyed with a reason instead
 * of offering a choice that always fails, and {@see refusalForAdd()} refuses it with its own reason
 * rather than with a message about stock.
 *
 * **(b) AN UNSELLABLE MEMBER MAKES THE BUNDLE UNAVAILABLE, NOT THE SELECTION INVALID.** A member
 * that is out of stock is not the shopper's mistake, so {@see offer()} marks it and the selector
 * does not offer it; and when what remains cannot satisfy the definition — a fixed bundle missing
 * a member, or a flexible one with fewer offerable members than `select_min` — the whole selector
 * is replaced by one sentence rather than rendering a chooser that cannot be completed. The
 * decision is recorded in the J62 document.
 */
final class BundleBasket
{
    /*
     * EVERY REASON THIS CLASS CAN RETURN IS DECLARED IN `BundleRefusalMessages`, INCLUDING THE ONES
     * ONLY THIS CLASS CAN OBSERVE — and there is deliberately no second name for any of them here.
     *
     * A `public const MEMBER_GONE = BundleRefusalMessages::MEMBER_GONE;` alias would read as a
     * courtesy and would be the duplicated-figure hazard `CLAUDE.md` records: two names for one
     * fact, only one of which the message map is keyed on. The reason set and the sentence set are
     * therefore the same list in one file, which is what makes
     * `BundleRefusalMessages::knows()` a usable ratchet — a reason added here with no sentence
     * reddens a test instead of reaching a shopper as a blank toast.
     */

    public function __construct(private ?ProductBundleDefinitions $definitions = null)
    {
        $this->definitions = $definitions ?: new ProductBundleDefinitions();
    }

    /**
     * WHAT THE SELECTOR MAY OFFER FOR ONE BUNDLE — the view's whole input, decided here.
     *
     * Returned shape:
     *
     *     ['kind' => 'flexible',
     *      'select_min' => 2, 'select_max' => 3,
     *      'members' => [['product' => Product, 'min' => 0, 'max' => 2, 'offerable' => true,
     *                     'reason' => ''], …],
     *      'offerable' => true,              // can a shopper complete this selector at all?
     *      'reason' => '']                   // why not, when they cannot
     *
     * EVERY MEMBER IS LISTED, offerable or not, so the selector can say *"this one is out of
     * stock"* rather than silently showing a shorter bundle than the merchant composed — a shopper
     * who is shown four of five members and no explanation reads the fifth as never having existed.
     * `ShopperBundleSelectorTest` drives both halves.
     *
     * @return array<string, mixed>  `[]` when this product has no bundle, or the column is absent
     */
    public function offer(mixed $store, mixed $parentProduct): array
    {
        if (! CartBundleSelection::available() || ! is_object($store) || ! is_object($parentProduct)) {
            return [];
        }

        $storeId = filter_var($store->id ?? null, FILTER_VALIDATE_INT);
        $parentId = filter_var($parentProduct->id ?? null, FILTER_VALIDATE_INT);

        if ($storeId === false || $storeId < 1 || $parentId === false || $parentId < 1) {
            return [];
        }

        $bundle = $this->definitions->forProduct($storeId, $parentId);

        if ($bundle === null) {
            return [];
        }

        $rows = $this->memberRows($storeId, $bundle->productIds());
        $countsStock = SaleAvailability::storeCountsStock($store);

        $members = [];
        $offerableCount = 0;

        foreach ($bundle->productIds() as $id) {
            $range = $bundle->allowedRangeOf($id);
            $row = $rows[$id] ?? null;
            $reason = $this->memberRefusal($row, $countsStock);

            $members[] = [
                'product' => $row,
                'product_id' => $id,
                'min' => $range['min'],
                'max' => $range['max'],
                'offerable' => $reason === '',
                'reason' => $reason,
            ];

            if ($reason === '') {
                $offerableCount++;
            }
        }

        /*
         * CAN THE SHOPPER COMPLETE IT? Asked from the bundle's OWN limits, not from a rule of this
         * class's: a fixed bundle needs every member (`selectMinimum()` is the member count, which
         * `ProductBundle::fixedFrom()` sets), and a flexible one needs at least `select_min`
         * offerable members. One expression serves both because `ProductBundle` already made a
         * fixed bundle a special case of the same check — "one checker, two kinds", its words.
         */
        $offerable = $offerableCount >= $bundle->selectMinimum();

        return [
            'bundle' => $bundle,
            'kind' => $bundle->kind(),
            'select_min' => $bundle->selectMinimum(),
            'select_max' => $bundle->selectMaximum(),
            'members' => $members,
            'offerable' => $offerable,
            'reason' => $offerable ? '' : BundleRefusalMessages::MEMBER_UNAVAILABLE,
        ];
    }

    /**
     * WHY A SHOPPER'S SELECTION CANNOT BE ADDED — `''` when it can.
     *
     * THE ORDER OF THE THREE QUESTIONS IS LOAD-BEARING. The storage question comes first because
     * nothing can be recorded without the column; then the DEFINITION's own verdict, from
     * `ProductBundle::refusalForSelection()` and nowhere else; then the product rows. That puts the
     * shopper's own mistake ("you chose four when three is the limit") ahead of the merchant's
     * ("one of these is out of stock"), which is the order they can act in — and it means a
     * selection that is wrong for BOTH reasons is reported as the one the shopper can fix.
     *
     * @param  array<int|string, int|string>  $selection  product id => quantity, from the request
     * @return array{0: string, 1: ?ProductBundle, 2: array<int, string>}  reason, the bundle, names
     */
    public function refusalForAdd(mixed $store, mixed $parentProduct, array $selection): array
    {
        if (! CartBundleSelection::available()) {
            return [BundleRefusalMessages::STORAGE_ABSENT, null, []];
        }

        $storeId = filter_var(is_object($store) ? ($store->id ?? null) : null, FILTER_VALIDATE_INT);
        $parentId = filter_var(is_object($parentProduct) ? ($parentProduct->id ?? null) : null, FILTER_VALIDATE_INT);

        if ($storeId === false || $storeId < 1 || $parentId === false || $parentId < 1) {
            return [BundleRefusalMessages::PARENT_GONE, null, []];
        }

        $bundle = $this->definitions->forProduct($storeId, $parentId);

        if ($bundle === null) {
            return [BundleRefusalMessages::DEFINITION_WITHDRAWN, null, []];
        }

        $chosen = CartBundleSelection::selectionMap($selection);
        $rows = $this->memberRows($storeId, $bundle->productIds());
        $names = [];

        foreach ($rows as $id => $row) {
            $names[$id] = (string) ($row->name ?? '');
        }

        /*
         * THE DEFINITION'S OWN VERDICT, AND THE ONLY VALIDATOR IN THIS FEATURE.
         *
         * `$chosen` and not `$selection`, so the validator sees exactly the map that will be
         * STORED: `selectionMap()` sums repeats, which is also what `refusalForSelection()` does
         * internally, and handing it the raw bag would mean the stored document could describe a
         * basket that is not the one that was checked.
         */
        $refusal = $bundle->refusalForSelection($chosen);

        if ($refusal !== '') {
            return [$refusal, $bundle, $names];
        }

        $countsStock = SaleAvailability::storeCountsStock($store);

        foreach (array_keys($chosen) as $id) {
            $memberRefusal = $this->memberRefusal($rows[$id] ?? null, $countsStock);

            if ($memberRefusal !== '') {
                return [$memberRefusal, $bundle, $names];
            }
        }

        return ['', $bundle, $names];
    }

    /**
     * WRITE A VALIDATED SELECTION INTO THE BASKET. Returns the group token, or `''`.
     *
     * THE CALLER MUST HAVE CALLED {@see refusalForAdd()} AND SEEN `''` FIRST, and this method does
     * not re-ask — a check that can never disagree with the one before it is a trap rather than
     * depth, which `.claude/skills/store-syria-laravel-tenancy` §6.12(d) records: it cannot fail a
     * test, so it cannot be evidence of anything. What this method DOES re-derive, because it must,
     * is the member rows: it writes `carts.product_id` from a row it looked up with the store
     * predicate itself, never from the selection's key.
     *
     * `$customerId` is the AUTHENTICATED `customers`-guard id or null; `$guestCookie` is the guest's
     * own `cart` identifier. Exactly one of them names the basket, and when neither does nothing is
     * written.
     *
     * @param  array<int|string, int|string>  $selection
     */
    public function add(
        mixed $store,
        mixed $parentProduct,
        ProductBundle $bundle,
        array $selection,
        ?int $customerId,
        ?string $guestCookie
    ): string {
        if (! CartBundleSelection::available()) {
            return '';
        }

        $storeId = (int) $store->id;
        $parentId = (int) $parentProduct->id;
        $chosen = CartBundleSelection::selectionMap($selection);
        $rows = $this->memberRows($storeId, array_keys($chosen));

        if ($chosen === [] || $rows === []) {
            return '';
        }

        $isGuest = ! ($customerId !== null && $customerId > 0);

        if ($isGuest && ! is_string($guestCookie)) {
            return '';
        }

        $group = CartBundleSelection::newGroup();
        $document = CartBundleSelection::forWrite($parentId, $bundle->kind(), $chosen, $group);

        if ($document === []) {
            // forWrite() refused the document, so nothing may be written: an ungrouped set of
            // member lines is exactly the state this feature exists to make impossible.
            return '';
        }

        foreach ($chosen as $productId => $quantity) {
            $product = $rows[$productId] ?? null;

            if ($product === null) {
                continue;
            }

            $cart = new Cart();
            $cart->customer_id = $isGuest ? 0 : $customerId;
            $cart->product_id = $product->id;
            $cart->variant_id = 0;
            $cart->qty = $quantity;
            /*
             * THE LINE'S OWN PRICE, byte-for-byte what `CartController::product_cartlist()` writes
             * for a loose add of the same product. NOT a bundle price: both cart readers recompute
             * from `Product::ProductPrice()` and ignore this column, and the bundle's discount is
             * the engine's to apply. See §1 on the class.
             */
            $cart->price = floatval($product->final_price) * $quantity;
            $cart->store_id = $storeId;

            if ($isGuest) {
                $cart->cookie_session_id = $guestCookie;
            }

            /*
             * `J8` — the delisted-product name snapshot, through its own rule. SPREAD, not
             * assigned, so a `save()` cannot reference a column that is absent in production; the
             * class refuses a product whose own `store_id` is not EXACTLY this store's, which these
             * rows always are because `memberRows()` named the column.
             */
            foreach (CartProductSnapshot::forWrite($product, $storeId) as $column => $value) {
                $cart->{$column} = $value;
            }

            foreach ($document as $column => $value) {
                $cart->{$column} = $value;
            }

            $cart->save();
        }

        return $group;
    }

    /**
     * EVERY BUNDLE IN THIS BASKET, RE-VALIDATED AGAINST THE DEFINITION AS IT STANDS NOW.
     *
     * Shape, one entry per group token:
     *
     *     ['group' => 'a1b2…', 'parent_id' => 10, 'parent' => Product|null,
     *      'kind' => 'flexible', 'lines' => [['product_id' => 21, 'qty' => 2, 'name' => '…'], …],
     *      'refusal' => '', 'message' => '']
     *
     * THE SELECTION IS REBUILT FROM THE ROWS, NOT FROM THE STORED INTENT, and that is the whole
     * point of re-validating: the shopper may have changed a quantity or removed a line with the
     * ordinary basket controls, which this feature does not change. The stored intent is still read
     * — it is where `parent` and `kind` come from — but the thing handed to
     * `refusalForSelection()` is what is really in the basket.
     *
     * @return array<string, array<string, mixed>>  keyed by group token, insertion-ordered
     */
    public function groupsFor(mixed $store, ?int $customerId, ?string $guestCookie): array
    {
        if (! CartBundleSelection::available() || ! is_object($store)) {
            return [];
        }

        $storeId = filter_var($store->id ?? null, FILTER_VALIDATE_INT);

        if ($storeId === false || $storeId < 1) {
            return [];
        }

        $groups = [];

        foreach ($this->basketRows($storeId, $customerId, $guestCookie) as $row) {
            $document = CartBundleSelection::on($row);

            if ($document === []) {
                continue;
            }

            $token = $document['group'];

            if (! isset($groups[$token])) {
                $groups[$token] = [
                    'group' => $token,
                    'parent_id' => $document['parent'],
                    'kind' => $document['kind'],
                    'lines' => [],
                    'refusal' => '',
                    'message' => '',
                ];
            }

            $groups[$token]['lines'][] = [
                'cart_id' => (int) $row->id,
                'product_id' => (int) $row->product_id,
                'qty' => (int) $row->qty,
                'name' => (string) ($row->product_data->name ?? CartProductSnapshot::nameOn($row)),
            ];
        }

        foreach ($groups as $token => $group) {
            $groups[$token] = $this->revalidate($storeId, $group);
        }

        return $groups;
    }

    /**
     * REMOVE ONE BUNDLE FROM THE BASKET. Returns how many lines went.
     *
     * The token narrows a set that is already the principal's own — see §2 on the class. It cannot
     * widen it, so a forged or borrowed token deletes nothing.
     *
     * THE ROWS ARE DELETED ONE AT A TIME, THROUGH THE MODEL, and not with a `whereIn(...)->delete()`
     * over the token. Two reasons, both measured in this project: `carts.bundle_selection` is a
     * TEXT column and the document is only canonical because {@see CartBundleSelection::forWrite()}
     * built it, so matching on its bytes would be matching on a serialisation rather than on a
     * fact; and `Cart` is `Cachable`, so an Eloquent delete flushes the model cache while a raw
     * builder delete leaves later Eloquent reads — route-model binding included — serving the
     * pre-delete rows (`CLAUDE.md`'s measured pair).
     */
    public function remove(mixed $store, ?int $customerId, ?string $guestCookie, mixed $group): int
    {
        if (! CartBundleSelection::available() || ! CartBundleSelection::isGroup($group) || ! is_object($store)) {
            return 0;
        }

        $storeId = filter_var($store->id ?? null, FILTER_VALIDATE_INT);

        if ($storeId === false || $storeId < 1) {
            return 0;
        }

        $removed = 0;

        foreach ($this->basketRows($storeId, $customerId, $guestCookie) as $row) {
            if (CartBundleSelection::groupOn($row) !== $group) {
                continue;
            }

            $row->delete();
            $removed++;
        }

        return $removed;
    }

    /**
     * ONE GROUP'S VERDICT. See {@see groupsFor()} for why the selection is rebuilt from the rows.
     *
     * @param  array<string, mixed>  $group
     * @return array<string, mixed>
     */
    private function revalidate(int $storeId, array $group): array
    {
        $parent = $this->memberRows($storeId, [$group['parent_id']])[$group['parent_id']] ?? null;
        $group['parent'] = $parent;

        if ($parent === null) {
            $group['refusal'] = BundleRefusalMessages::PARENT_GONE;
            $group['message'] = BundleRefusalMessages::forReason($group['refusal']);

            return $group;
        }

        $bundle = $this->definitions->forProduct($storeId, $group['parent_id']);

        if ($bundle === null) {
            $group['refusal'] = BundleRefusalMessages::DEFINITION_WITHDRAWN;
            $group['message'] = BundleRefusalMessages::forReason($group['refusal']);

            return $group;
        }

        $actual = [];
        $names = [];

        foreach ($group['lines'] as $line) {
            $actual[$line['product_id']] = ($actual[$line['product_id']] ?? 0) + $line['qty'];
            $names[$line['product_id']] = $line['name'];
        }

        $refusal = $bundle->refusalForSelection($actual);

        if ($refusal !== '') {
            $group['refusal'] = $refusal;
            $group['message'] = BundleRefusalMessages::forReason($refusal, $bundle, $actual, $names);
        }

        return $group;
    }

    /**
     * WHY A MEMBER CANNOT BE OFFERED — `''` when it can. See §5 on the class for both rules.
     *
     * @param  object|null  $row  the member's product row, resolved in this store
     */
    private function memberRefusal(mixed $row, bool $storeCountsStock): string
    {
        if (! is_object($row)) {
            return BundleRefusalMessages::MEMBER_GONE;
        }

        if ((int) ($row->variant_product ?? 0) === 1) {
            return BundleRefusalMessages::MEMBER_NEEDS_VARIANT;
        }

        $availability = SaleAvailability::forRow($row, $storeCountsStock);

        return $availability['sellable'] ? '' : BundleRefusalMessages::MEMBER_UNAVAILABLE;
    }

    /**
     * THE STORE'S OWN PRODUCT ROWS FOR THESE IDS, keyed by id.
     *
     * The `products.store_id` predicate is the point: `Product` is outside
     * `config/tenancy.php`'s `scoped_models`, so `Product::find()` and route-model binding both
     * reach every tenant's catalogue — the S19 stock drain. A missing key in the answer means
     * "not this store's, or gone", and the two are deliberately the same answer HERE: a shopper is
     * not told whether a product belongs to somebody else.
     *
     * @param  list<int>  $ids
     * @return array<int, Product>
     */
    private function memberRows(int $storeId, array $ids): array
    {
        $wanted = [];

        foreach ($ids as $id) {
            $parsed = filter_var($id, FILTER_VALIDATE_INT);

            if ($parsed !== false && $parsed > 0) {
                $wanted[$parsed] = $parsed;
            }
        }

        if ($wanted === []) {
            return [];
        }

        $out = [];

        foreach (Product::query()
            ->where('products.store_id', $storeId)
            ->whereIn('products.id', array_values($wanted))
            ->get() as $row) {
            $out[(int) $row->id] = $row;
        }

        return $out;
    }

    /**
     * THE BASKET'S OWN ROWS, keyed on the PRINCIPAL and narrowed to this store.
     *
     * `Cart::forCustomer()` and `Cart::forGuestCookie()` are used rather than a bare `where`,
     * because both refuse an identifier of the wrong shape by matching NOTHING: a `''`
     * `customer_id` read as 0 by MySQL's non-strict mode once deleted every guest's row for a
     * product, and a null `cart` cookie once selected every logged-in customer's rows (P1-SEC-23 /
     * P1-SEC-24, recorded on those scopes). `withoutGlobalScopes()` is NOT used — the two
     * predicates here are the real ones and the global scope's presence or absence changes neither.
     *
     * @return \Illuminate\Support\Collection<int, Cart>
     */
    private function basketRows(int $storeId, ?int $customerId, ?string $guestCookie)
    {
        $query = Cart::query()->with('product_data')->where('carts.store_id', $storeId);

        if ($customerId !== null && $customerId > 0) {
            return $query->forCustomer($customerId)->orderBy('carts.id')->get();
        }

        if (! is_string($guestCookie) || $guestCookie === '') {
            return collect();
        }

        return $query->forGuestCookie($guestCookie)->orderBy('carts.id')->get();
    }
}
