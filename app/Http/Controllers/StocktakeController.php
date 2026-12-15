<?php

namespace App\Http\Controllers;

use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Policies\UserPolicy;
use App\Services\MerchantPermissions;
use App\Services\ProductStockService;
use App\Services\StockCorrections;
use App\Support\Commerce\InventoryFigures;
use App\Support\Commerce\InventoryQuantities;
use App\Support\Commerce\StocktakeOutcomes;
use App\Support\Tenancy\OperatorStoreSelection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * `INV-003` — THE STOCKTAKE AND ADJUSTMENT SCREEN: THE FIRST DOOR THAT MOVES A STOCK FIGURE ON
 * PURPOSE.
 * =================================================================================================
 *
 * Every other writer of `products.product_stock` changes it while doing something else -- an order
 * takes units, a merchant edits a product, an importer overwrites a catalogue. This is the only
 * door whose purpose IS the figure: *"I counted the shelf and there are seven"*, and *"two of these
 * were damaged"*.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT THIS CLASS DOES NOT CONTAIN, AND WHY THAT IS THE POINT
 * -------------------------------------------------------------------------------------------------
 *
 * **NOT ONE STOCK WRITE.** Both operations go through
 * {@see ProductStockService::applyCountedStock()} and {@see ProductStockService::adjustStock()},
 * which are methods on the file `Inv005ReservationPointTest::DECLARED_STOCK_MUTATORS` already
 * declares as the stock engine. `ARCH-002` forbids a second one, and CLAUDE.md's measurement says
 * why it would be worse than untidy: `Model::query()->decrement()` flushes the model cache and
 * `DB::table()->decrement()` does NOT, so a figure written raw here and read back through Eloquent
 * -- including by route-model binding -- would serve the pre-write row, and under
 * `CACHE_STORE=array` it would read clean for the rest of the test.
 *
 * **NO ARITHMETIC AND NO SECOND AVAILABILITY RULE.** The screen's figures come from
 * {@see InventoryFigures::forLine()}, the one engine the stock-levels screen and the admin API door
 * both read, so the browser cannot show a merchant a figure their phone disagrees with.
 *
 * **NO SENTENCES.** Every outcome's words live in {@see StocktakeOutcomes}, for the reason that
 * class records: the two reserved-stock release doors were written a day apart and spelled one
 * refusal two ways.
 *
 * -------------------------------------------------------------------------------------------------
 * THE GATE: THREE LIMBS IN THIS ORDER, AND EVERY ONE OF THEM HAS COST THIS REPOSITORY SOMETHING
 * -------------------------------------------------------------------------------------------------
 *
 *   1. **THE PLATFORM OPERATOR FIRST.** There is no super-admin bypass in this codebase: operator
 *      status is a string comparison on `users.type` and `isAbleTo()` ALONE REFUSES the one
 *      principal who may do anything. {@see UserPolicy::isOperator()} is asked first.
 *   2. **THE TENANT OWNER SECOND.** A merchant created before a permission name existed holds no
 *      Laratrust role at all, so a permission-only check locks them out of their own stock -- the
 *      lockout this repository has already paid for once, when six finance permission names were
 *      gated on names nothing seeded.
 *   3. **THE SEEDED PERMISSION, SCOPED TO THIS STORE.** No new permission name is introduced: a
 *      name absent from `Utility::addNewData()` can be held by no role, so gating on one is a
 *      permanent refusal for everybody.
 *
 * **AND THE PERMISSIONS ARE A PAIR, NOT ONE NAME.** The screen reads on `Manage Products` and both
 * writes require `Edit Products` -- the same split the reserved-stock doors use, and for a stronger
 * reason here: `Manage Products` is what the stock-levels screen this one is reached from already
 * asks for, so a merchant who may LOOK at their figures is not thereby allowed to move them.
 *
 * **NO STORE, NO SCREEN -- AND THE STORE IS ASKED FOR BEFORE THE PERMISSION.** `getCurrentStore()`
 * answers a literal `1` for a `super admin` who has chosen nothing, and store 1 is a real
 * merchant's store, so {@see OperatorStoreSelection::reportStoreId()} is the reader. The ordering
 * is `InventoryController`'s and its reason is the same: `MerchantPermissions::allows($user, …, 0)`
 * would evaluate store-scoped roles against a store matching none of them and answer "no" for a
 * reason that has nothing to do with the grant.
 *
 * -------------------------------------------------------------------------------------------------
 * BOTH WRITES ARE POST AND THE LINE COMES FROM THE BODY, CONFINED HERE
 * -------------------------------------------------------------------------------------------------
 *
 * Four handlers on the product pages were once GETs that wrote a column from query input, so an
 * `<img src>` on any page a signed-in merchant visited flipped a row with no token and no click. A
 * door that moves a sellable total is the last place that may happen.
 *
 * `Product` carries a `StoreScope` and is in NO `scoped_models` list, so the scope adds no predicate
 * for any principal and `Product::find($id)` reaches every tenant's catalogue -- the S19 stock
 * drain. The lookup here is deliberately UNFILTERED and the comparison is the control, so *"not
 * yours"* and *"no such product"* stay different sentences: both arrive as a flash message on a
 * redirect, so the sentence is the only thing that can tell a merchant chasing a stale link from a
 * merchant chasing somebody else's product.
 *
 * @see \App\Services\ProductStockService::applyCountedStock()
 * @see \App\Support\Commerce\StocktakeOutcomes
 * @see \App\Services\StockCorrections
 */
class StocktakeController extends Controller
{
    /**
     * The read permission. SEEDED by `Utility::addNewData()`; asserted as a premise by the suite.
     *
     * **PUBLIC BECAUSE THE API DOOR ASKS THE SAME QUESTION, AND MUST NOT HOLD ITS OWN COPY OF THE
     * ANSWER.** {@see \App\Http\Controllers\Api\StocktakeApiController} names these two constants
     * and calls {@see permits()} directly, which is what `WarehouseController` does for the warehouse
     * doors and for the same reason: a second spelling of a permission name is a second thing to get
     * wrong, and the one that would go wrong silently is the PAIR — a door that asked the read name
     * for a write would hand `Manage Products` the power to move a sellable total.
     */
    public const READ_PERMISSION = 'Manage Products';

    /** The write permission. Also seeded, and narrower: see the class docblock and {@see READ_PERMISSION}. */
    public const WRITE_PERMISSION = 'Edit Products';

    /** One page of the catalogue. A real store's product list is not a page. */
    private const PER_PAGE = 20;

    /**
     * THE SCREEN: every product and variant with what is recorded, promised and free, and a form on
     * each line carrying the figure it was shown.
     *
     * The shown figure travels in the form as a hidden field and is what makes the count safe --
     * see {@see ProductStockService::applyCountedStock()}. It is NOT a tenancy or an authorization
     * input: it is compared against the column and can only ever cause a refusal.
     */
    public function index(Request $request)
    {
        $resolved = $this->resolveStore(self::READ_PERMISSION);

        if (! is_int($resolved)) {
            return $resolved;
        }

        /* RE-READ RATHER THAN RETURNED FROM `resolveStore()`: that method answers a store id or a
           refusal, and widening it to a tuple would make every caller unpack something only this
           one needs. `instanceof User` is already guaranteed by having got here. */
        $user = auth('web')->user();

        /* THE WHOLE TENANCY CONTROL FOR THIS LIST, because the scope adds nothing for Product. */
        $products = Product::where('store_id', $resolved)
            ->orderBy('name')
            ->paginate(self::PER_PAGE);

        $reserved = InventoryQuantities::reservedAcross($resolved);
        $held = \App\Services\StockHolds::heldAcross($resolved);

        $rows = [];

        foreach ($products as $product) {
            $rows[$product->id] = [
                'product' => InventoryFigures::forLine(
                    $resolved,
                    (int) $product->id,
                    InventoryQuantities::NO_VARIANT,
                    $reserved,
                    $held
                ),
                'variants' => $product->variant_product
                    ? $this->variantLines($resolved, (int) $product->id, $reserved, $held)
                    : [],
            ];
        }

        return view('stocktake.index', [
            'products' => $products,
            'rows' => $rows,
            'adjustmentReasons' => StockCorrections::ADJUSTMENT_EVENTS,
            /*
             * WHETHER TO RENDER THE FORMS AT ALL, ANSWERED BY THE SAME THREE LIMBS THE HANDLER USES
             * -- and NOT by Laratrust's `@permission` directive, which is what the sibling
             * reserved-stock view does and is wrong in one case that matters here. `@permission`
             * asks `isAbleTo()` alone, which REFUSES both the platform operator and a tenant owner
             * holding no Laratrust role; both are admitted by `permits()`. So that view can show a
             * merchant a read-only screen they are in fact entitled to write on, and the merchant
             * concludes the feature is broken. One question, one answer, asked in one place.
             */
            'mayWrite' => self::permits($user, $resolved, self::WRITE_PERMISSION),
            /* So the screen can say whether the history link will show anything. A READ. */
            'recordInstalled' => StockCorrections::available(),
        ]);
    }

    /**
     * A STOCKTAKE: the merchant counted the shelf.
     *
     * The order of the five steps is the thing to preserve. The store and the permission come
     * first, then the line is confined, then the figures are read, and only then is anything
     * written -- because a refusal cannot undo a write that preceded it. There is no transaction
     * here and none is wanted: the decision and the write are ONE conditional statement.
     */
    public function count(Request $request)
    {
        $resolved = $this->resolveStore(self::WRITE_PERMISSION);

        if (! is_int($resolved)) {
            return $resolved;
        }

        [$outcome, $model] = $this->line($request, $resolved);

        if ($model === null) {
            return $this->answer($outcome);
        }

        $counted = $request->input('counted');
        $shown = $request->input('shown');

        if (! is_numeric($counted) || (int) $counted < 0 || ! is_numeric($shown)) {
            return $this->answer(StocktakeOutcomes::NO_COUNT);
        }

        /* THE FIGURE BEFORE, READ FROM THE ROW AND NOT FROM THE FORM. The form's `shown` is what
           the merchant saw and is the write's PREDICATE; the correction row must state what was
           really there, or the history answers "9 -> 7" about a row that held 8. */
        $before = $this->currentFigure($model);

        $result = app(ProductStockService::class)->applyCountedStock($model, (int) $counted, (int) $shown);

        if ($result['applied']) {
            $this->record($resolved, $model, $before, $result['remaining'], StockCorrections::EVENT_STOCKTAKE_COUNT, $request);

            return $this->answer(StocktakeOutcomes::COUNTED);
        }

        if ($result['reason'] === ProductStockService::UNCHANGED) {
            /*
             * A COUNT THAT AGREED IS STILL RECORDED, AND THE ALTERNATIVE WAS THE OBVIOUS CHOICE.
             *
             * Nothing was written to the stock column, so the easy reading is that there is nothing
             * to record. But the row this writes says *"the shelf was counted on the 6th and it
             * agreed"*, which is a fact about how the stock is managed and exactly the kind the
             * history exists to surface. Recording only the counts that found a discrepancy would
             * make the history UNDERSTATE how carefully a merchant checks their stock -- and a
             * merchant looking for "when did I last count this?" would be told "never" about a
             * shelf they counted weekly.
             *
             * `before` and `after` are the same figure on purpose. The table has no `direction` and
             * no `quantity` column at all (`D-15`), so a row stating one position twice cannot be
             * added up into anything and reads as what it is.
             */
            $this->record($resolved, $model, $before, $before, StockCorrections::EVENT_STOCKTAKE_COUNT, $request);

            return $this->answer(StocktakeOutcomes::UNCHANGED);
        }

        return $this->answer(
            $result['reason'] === ProductStockService::FIGURE_MOVED
                ? StocktakeOutcomes::FIGURE_MOVED
                : StocktakeOutcomes::NO_COUNT
        );
    }

    /**
     * AN ADJUSTMENT: units were damaged, lost, found or put back, and the merchant says which.
     *
     * The reason is narrowed to {@see StockCorrections::ADJUSTMENT_EVENTS} HERE rather than in the
     * service, for the reason that constant records: the service's vocabulary serves every writer
     * and a merchant must not be able to file their own edit as `product_update` and make it look
     * like the product form's.
     */
    public function adjust(Request $request)
    {
        $resolved = $this->resolveStore(self::WRITE_PERMISSION);

        if (! is_int($resolved)) {
            return $resolved;
        }

        [$outcome, $model] = $this->line($request, $resolved);

        if ($model === null) {
            return $this->answer($outcome);
        }

        $reason = $request->input('reason');

        if (! is_string($reason) || ! in_array($reason, StockCorrections::ADJUSTMENT_EVENTS, true)) {
            return $this->answer(StocktakeOutcomes::NO_REASON);
        }

        $delta = $request->input('delta');

        if (! is_numeric($delta) || (int) $delta === 0) {
            return $this->answer(StocktakeOutcomes::NO_DELTA);
        }

        $before = $this->currentFigure($model);

        $result = app(ProductStockService::class)->adjustStock($model, (int) $delta);

        if ($result['applied']) {
            $this->record($resolved, $model, $before, $result['remaining'], $reason, $request);

            return $this->answer(StocktakeOutcomes::ADJUSTED);
        }

        return $this->answer(
            $result['reason'] === ProductStockService::INSUFFICIENT
                ? StocktakeOutcomes::NOT_ENOUGH_TO_REMOVE
                : StocktakeOutcomes::NO_DELTA
        );
    }

    // =============================================================================================

    /**
     * THE LINE THIS REQUEST MAY WRITE, or a refusal reason and no model.
     *
     * The product read is UNFILTERED on purpose and the `store_id` comparison below is the control
     * -- see the class docblock.
     *
     * THE VARIANT READ NAMES `product_id` AND DELIBERATELY NOT `store_id`, which is the opposite of
     * what a reader will expect from a write target, so the argument is here rather than inferred.
     * `product_variants.store_id` is `->nullable()` (measured) and only the merchant product form
     * fills it, so a legacy or imported variant of THIS merchant's own product carries NULL --
     * keying on that column would make such a variant impossible to count or write off, which is
     * the whole purpose of this screen. What proves ownership instead is the chain: the parent
     * product's `store_id` was compared one statement earlier, and the variant is keyed on
     * `product_id`, so a row reached here provably belongs to a product this store owns. That is
     * the same confinement the lane coordinator ordered for `InventoryQuantities::recordedFor()`
     * on 2026-12-06 after it reported `recorded = 0` for units a store really had, and the shape
     * `InventoryController::history()` already uses on this table.
     *
     * Both directions are asserted: {@see \Tests\Feature\Commerce\Inv003StocktakeScreenTest::test_a_legacy_variant_with_no_store_id_is_still_countable}
     * and {@see \Tests\Feature\Commerce\Inv003StocktakeScreenTest::test_a_variant_of_another_product_is_refused}.
     *
     * @return array{0: string, 1: Product|ProductVariant|null}
     */
    private function line(Request $request, int $storeId): array
    {
        $productId = $request->input('product_id');

        if (! is_numeric($productId) || (int) $productId <= 0) {
            return [StocktakeOutcomes::UNKNOWN_PRODUCT, null];
        }

        $product = Product::query()->whereKey((int) $productId)->first();

        if ($product === null) {
            return [StocktakeOutcomes::UNKNOWN_PRODUCT, null];
        }

        if ((int) $product->store_id !== $storeId) {
            return [StocktakeOutcomes::FOREIGN_PRODUCT, null];
        }

        $variantId = $request->input('variant_id');

        if (! is_numeric($variantId) || (int) $variantId <= 0) {
            return ['', $product];
        }

        /* NO `store_id` HERE, BY THE ARGUMENT IN THIS METHOD'S DOCBLOCK: the parent product was
           store-checked above and a variant is keyed on `product_id`, so the chain is the proof
           and the nullable column would only drop a legacy row. */
        $variant = ProductVariant::query()
            ->whereKey((int) $variantId)
            ->where('product_id', (int) $product->id)
            ->first();

        if ($variant === null) {
            return [StocktakeOutcomes::UNKNOWN_VARIANT, null];
        }

        return ['', $variant];
    }

    /**
     * The figure in the row RIGHT NOW, read fresh.
     *
     * A best-effort `before` and said to be one: `stock_corrections` is an event log that `D-15`
     * forbids summing into a balance, so a `before` taken a few microseconds early is a true
     * statement about what this door observed and never an authority on anything.
     */
    private function currentFigure($model): ?int
    {
        $column = $model instanceof ProductVariant ? 'stock' : 'product_stock';
        $class = $model instanceof ProductVariant ? ProductVariant::class : Product::class;

        $value = $class::query()->whereKey($model->id)->value($column);

        return $value === null ? null : (int) $value;
    }

    /** The correction row. Best-effort by design: {@see StockCorrections::record()} never throws. */
    private function record(int $storeId, $model, ?int $before, ?int $after, string $event, Request $request): void
    {
        $isVariant = $model instanceof ProductVariant;

        StockCorrections::record([
            'store_id' => $storeId,
            'product_id' => $isVariant ? (int) $model->product_id : (int) $model->id,
            'variant_id' => $isVariant ? (int) $model->id : StockCorrections::NO_VARIANT,
            'quantity_before' => $before,
            'quantity_after' => $after,
            'source' => StockCorrections::SOURCE_STOCKTAKE,
            'event' => $event,
            /* `auth('web')` NAMED. The default guard is whatever was last signed in, and a visitor
               holds a `web` and a `customers` session at once because registration is open. */
            'actor_id' => auth('web')->id(),
            'note' => is_string($request->input('note')) ? $request->input('note') : null,
        ]);
    }

    /**
     * ONE FLASH, TWO KEYS, AND THE SENTENCE COMES FROM THE VOCABULARY.
     *
     * Collapsed to two branches on purpose: an eleven-arm `match` at the door is how the eleven
     * sentences at the reserved-stock doors came to have two spellings.
     */
    private function answer(string $outcome)
    {
        $sentence = __(StocktakeOutcomes::phrase($outcome));

        return StocktakeOutcomes::isSuccess($outcome)
            ? redirect()->back()->with('success', $sentence)
            : redirect()->back()->with('error', $sentence);
    }

    /**
     * The store this request may act in, or a refusal.
     *
     * One place, for `InventoryController`'s stated reason: seven copies of a counter-intuitive
     * ordering is seven chances to get it wrong once.
     *
     * @return int|\Illuminate\Http\RedirectResponse
     */
    private function resolveStore(string $permission)
    {
        /* `auth('web')` NAMED, and `instanceof User` on top: a `Customer` and a `DeliveryBoy` are
           not Laratrust subjects and `isAbleTo()` on one is a FATAL. */
        $user = auth('web')->user();

        if (! $user instanceof User) {
            return redirect()->route('dashboard')->with('error', __('Permission denied.'));
        }

        $storeId = OperatorStoreSelection::reportStoreId();

        if ($storeId <= 0) {
            return redirect()->route('dashboard')->with('error', __('No store is selected.'));
        }

        if (! self::permits($user, $storeId, $permission)) {
            return redirect()->route('dashboard')->with('error', __('Permission denied.'));
        }

        return $storeId;
    }

    /**
     * Operator, then the tenant owner, then the seeded permission scoped to this store.
     *
     * **PUBLIC STATIC SO THE API DOOR CALLS THIS METHOD RATHER THAN REPRODUCING IT**, which is the
     * arrangement `WarehouseController::permits()` already has and the only one that keeps the ORDER
     * of the limbs — which IS the control — in a single place. A copy on the API side would be three
     * limbs that could be reordered by somebody who did not know that `isAbleTo()` alone refuses the
     * platform operator, and the resulting defect is invisible to any test that drives only a
     * merchant.
     *
     * Static rather than an instance method for the same reason it is there: the API controller is a
     * different class, and making it extend this one would inherit three web handlers that return
     * redirects onto a surface that must never answer a 302.
     */
    public static function permits(User $user, int $storeId, string $permission): bool
    {
        if (UserPolicy::isOperator($user)) {
            return true;
        }

        // `creatorId()` returns `$this->id` for type admin/super admin, so this is "the root of
        // their own tenant" and not a second operator check.
        if ((int) $user->creatorId() === (int) $user->id) {
            return true;
        }

        return MerchantPermissions::allows($user, $permission, $storeId);
    }

    /** @return array<int, array{id: int, label: string, figures: array}> */
    private function variantLines(int $storeId, int $productId, array $reserved, array $held): array
    {
        /* `DB::table()` READ, so a large variant set is not pulled through the model cache. A raw
           read is safe; CLAUDE.md's hazard is a raw WRITE leaving Eloquent reads stale.

           `product_id` ONLY AND NOT `store_id`, for the reason `line()`'s docblock gives in full:
           the column is nullable, so it would hide a legacy variant of this merchant's own product
           from the only screen that can correct its figure, and the parent product -- store-checked
           by both callers before this runs -- is what proves ownership. THIS LIST AND THE WRITE
           PATH MUST AGREE: a variant offered a count box here that `line()` then refused would be
           a dead input, and the reverse would be a figure with no way to reach it. */
        $variants = DB::table('product_variants')
            ->where('product_id', $productId)
            ->orderBy('id')
            ->get(['id', 'variant', 'sku']);

        $out = [];

        foreach ($variants as $variant) {
            $out[] = [
                'id' => (int) $variant->id,
                'label' => trim((string) ($variant->variant ?? '')) !== ''
                    ? (string) $variant->variant
                    : (string) ($variant->sku ?? ''),
                'figures' => InventoryFigures::forLine(
                    $storeId,
                    $productId,
                    (int) $variant->id,
                    $reserved,
                    $held
                ),
            ];
        }

        return $out;
    }
}
