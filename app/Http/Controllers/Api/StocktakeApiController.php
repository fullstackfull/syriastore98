<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Controllers\StocktakeController;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Services\ProductStockService;
use App\Services\StockCorrections;
use App\Services\StockHolds;
use App\Support\Api\AdminApiStore;
use App\Support\Api\StockHoldPayload;
use App\Support\Commerce\InventoryFigures;
use App\Support\Commerce\InventoryQuantities;
use App\Support\Commerce\StocktakeOutcomes;
use App\Traits\ApiResponser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * `INV-003` — COUNTING THE SHELF, AND WRITING OFF WHAT IS GONE, FROM THE PHONE.
 * =================================================================================================
 *
 * `INV-003` is «حركات مخزنية وجرد وتحويلات وتسويات» — *stock movements, stocktakes, transfers and
 * adjustments*. Three of the four have reached the admin API: the movements are recorded by
 * `StockMovement` on every order path, and the transfer went up with the warehouse write doors. This
 * is the fourth, and it is the one a merchant standing in their own warehouse actually needs: the
 * other doors say WHERE units are, and this one is how a merchant says HOW MANY there really are.
 *
 * **WHAT WAS MISSING, MEASURED FROM BOTH SIDES.** The web panel has shipped `GET stocktake`,
 * `POST stocktake/count` and `POST stocktake/adjust` since 2026-12-06, with the screen, the gate,
 * both writes and the correction record. `routes/api.php` declared no stocktake route at all, and the
 * admin app had no screen that could move a stock figure on purpose. So a merchant who counted a
 * shelf could record it only by walking back to a desktop browser — and the figure they were
 * reconciling is the one every other screen of the app shows them.
 *
 * -------------------------------------------------------------------------------------------------
 * NOT ONE STOCK WRITE IS IN THIS FILE, AND NOT ONE SENTENCE EITHER
 * -------------------------------------------------------------------------------------------------
 *
 * Both writes go through {@see ProductStockService::applyCountedStock()} and
 * {@see ProductStockService::adjustStock()} — the methods
 * `Inv005ReservationPointTest::DECLARED_STOCK_MUTATORS` already declares as the stock engine, and the
 * ones the web twin calls. `ARCH-002` forbids a second engine, and CLAUDE.md says why it would be
 * worse than untidy here: `Model::query()->decrement()` flushes the model cache and
 * `DB::table()->decrement()` does not, so a figure written raw in this file and read back through
 * Eloquent — route-model binding included — would serve the pre-write row.
 *
 * Every outcome's words come from {@see StocktakeOutcomes::phrase()}, the same vocabulary the browser
 * prints, for the reason that class records: the two reserved-stock release doors were written a day
 * apart and spelled one refusal two ways. The figures come from {@see InventoryFigures::forLine()}
 * and are serialised by {@see StockHoldPayload::line()}, which is what `INV-002`'s own door publishes
 * — so the stocktake screen and the reserved-stock screen cannot show a merchant two different
 * `available` figures for one line.
 *
 * -------------------------------------------------------------------------------------------------
 * THE GATE IS THE WEB TWIN'S OWN METHOD, AND IT IS A PAIR OF PERMISSIONS RATHER THAN ONE
 * -------------------------------------------------------------------------------------------------
 *
 * {@see StocktakeController::permits()} is called directly — made `public static` for this door in
 * the same change, exactly as `WarehouseController::permits()` was for the warehouse doors. Its three
 * limbs, in the order that works:
 *
 *   1. **OPERATOR FIRST.** `permissions_as_gates => false`, so `@can()` and `$user->can()` are
 *      ALWAYS false in this codebase and `isAbleTo()` ALONE REFUSES THE PLATFORM OPERATOR.
 *   2. **THEN THE TENANT ROOT.** A merchant created before a permission name existed holds no
 *      Laratrust role at all; a permission-only check locks them out of their own stock.
 *   3. **THEN THE SEEDED PERMISSION, EVALUATED IN THIS STORE**, through `MerchantPermissions::allows()`
 *      and never `isAbleTo()` alone, which unions every role's permissions with no store predicate.
 *
 * **AND THE READ AND THE WRITE ASK DIFFERENT NAMES.** `GET stocktake` asks `Manage Products`; both
 * writes ask `Edit Products`. That split is the web twin's and its reason is stronger here than at
 * the reserved-stock doors: `Manage Products` is what every stock READ in this app already asks, so a
 * merchant's employee who may LOOK at the figures is not thereby allowed to move them. The read door
 * publishes `may_write`, answered by the same three limbs, so the app can hide a form it would be
 * refused rather than offering one that fails on submit.
 *
 * **THE STORE COMES FROM THE PRINCIPAL, NEVER FROM THE REQUEST.** {@see AdminApiStore::forPrincipal()}
 * selects among the principal's OWN stores only, so `?store_id=` narrows a set the server has already
 * bounded. **An operator who has named no merchant is refused** rather than served store 1, which is
 * narrower than the web twin's own guard: `OperatorStoreSelection::reportStoreId()` answers a literal
 * `1` for a `super admin` who has chosen nothing, and store 1 is a real merchant's store.
 *
 * **`custom.auth` IS NOT THE GATE.** It logs a token's owner into the guard matching the TOKENABLE
 * CLASS, so a `Customer`'s and a `DeliveryBoy`'s token both PASS it while `auth('web')` stays null.
 * All three kinds are driven by `Inv003StocktakeApiDoorTest`, because a `Customer` token takes the
 * SAFE branch of the shape that produced thirty-one measured defects in this codebase.
 *
 * -------------------------------------------------------------------------------------------------
 * WHY THIS DOOR MAY EXIST AT ALL, STATED PLAINLY BECAUSE THE FILE BESIDE IT SAYS THE OPPOSITE
 * -------------------------------------------------------------------------------------------------
 *
 * {@see WarehouseApiController}'s docblock closes: *"WHAT IS STILL NOT HERE, and this one IS a scope
 * decision: no stocktake and no adjustment. Both change `products.product_stock` — HOW MANY there are
 * rather than WHERE they are — which is a stock business rule and therefore an owner decision."* That
 * sentence was correct when written and is **superseded, not refuted**: the owner authorised stocktake
 * and adjustment on both surfaces on 2026-12-15, in those words, *"using the existing warehouse
 * business rules, permissions and audit history"* — which is what this file does and the reason it
 * introduces no rule, no permission name and no second history. The engineering claim is unchanged:
 * this door does move a sellable total, and it is now one the product is authorised to move.
 *
 * **THE AUTHORISATION DOES NOT TRAVEL FURTHER THAN THE DOOR.** Nothing here runs a migration, nothing
 * backfills a figure, and no historical quantity is invented: a correction row states the figure this
 * door observed before and after its own write, and `D-15` forbids summing that log into a balance.
 *
 * -------------------------------------------------------------------------------------------------
 * BOTH WRITES ARE POST, AND NEVER A 401
 * -------------------------------------------------------------------------------------------------
 *
 * Four handlers on the product pages were once GETs that wrote a column from query input, so an
 * `<img src>` on any page a signed-in merchant visited flipped a row with no token and no click. A
 * door that moves a sellable total is the last place that may happen.
 *
 * **NEVER A 401 ON ANY PATH**, because the shipped app force-clears its session on one. Every refusal
 * is `ApiResponser::error()`'s HTTP 200 with `status: 0`, each distinguishable by its `outcome` field
 * — the rule that matters, since a `status: 0` from a gate and a `status: 0` from a count that
 * disagreed are the same envelope and opposite facts.
 *
 * @see \App\Http\Controllers\StocktakeController  the web twin, whose gate, line confinement and
 *                                                 refusals this door imports rather than copies
 * @see \App\Support\Commerce\StocktakeOutcomes    the vocabulary both surfaces print
 * @see \App\Services\StockCorrections             the audit history both surfaces write
 */
class StocktakeApiController extends Controller
{
    use ApiResponser;

    /** One page of the catalogue. The web twin's own figure, and the warehouse door's. */
    public const PER_PAGE = 20;

    /**
     * `GET api/admin/stocktake` — every product and variant with what is recorded, promised and free.
     *
     *     store_id   optional; selects among the PRINCIPAL's own stores only {@see AdminApiStore}.
     *     page       optional; a later page of the catalogue.
     *     lang       optional; the language the sentences come back in.
     *
     * **`recorded` IS WHAT THE WRITE DOORS WANT BACK AS `shown`.** That round trip is the whole of
     * the optimistic predicate: {@see ProductStockService::applyCountedStock()} writes only while the
     * column still holds the figure the merchant was looking at, so a count typed against a figure
     * that has since moved is refused with `FIGURE_MOVED` instead of overwriting a sale. A client
     * that sent its own idea of the current figure, or omitted it, would defeat that — which is why
     * the field is published here and required there.
     */
    public function index(Request $request): JsonResponse
    {
        $resolved = $this->resolve($request, StocktakeController::READ_PERMISSION);

        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }

        $locale = AdminApiStore::locale($request, $this->principal());

        /* THE WHOLE TENANCY CONTROL FOR THIS LIST, because `Product` carries a `StoreScope` and is
           in NO `scoped_models` list, so the scope adds no predicate for any principal. */
        $products = Product::where('store_id', $resolved)
            ->orderBy('name')
            ->paginate(self::PER_PAGE, ['*'], 'page', $this->page($request));

        $reserved = InventoryQuantities::reservedAcross($resolved);
        $held = StockHolds::heldAcross($resolved);

        $rows = [];

        foreach ($products as $product) {
            $rows[] = [
                'product_id' => (int) $product->id,
                'name' => (string) ($product->name ?? ''),
                'variant_product' => (bool) $product->variant_product,
                'line' => StockHoldPayload::line(
                    (int) $product->id,
                    InventoryQuantities::NO_VARIANT,
                    (string) ($product->name ?? ''),
                    InventoryFigures::forLine(
                        $resolved,
                        (int) $product->id,
                        InventoryQuantities::NO_VARIANT,
                        $reserved,
                        $held
                    ),
                    $locale
                ),
                'variants' => $product->variant_product
                    ? $this->variantLines($resolved, (int) $product->id, $reserved, $held, $locale)
                    : [],
            ];
        }

        return $this->success([
            'store_id' => $resolved,
            /*
             * WHETHER TO OFFER THE FORMS AT ALL, answered by the same three limbs the write handlers
             * use and NOT by a permission name the app holds a copy of. The web twin passes exactly
             * this to its Blade for the reason its docblock gives: Laratrust's `@permission`
             * directive asks `isAbleTo()` alone, which refuses both the platform operator and a
             * tenant owner holding no role — so a screen built on it shows a read-only page to a
             * merchant who is in fact entitled to write, and the merchant concludes the feature is
             * broken.
             */
            'may_write' => StocktakeController::permits(
                $this->principal(),
                $resolved,
                StocktakeController::WRITE_PERMISSION
            ),
            /*
             * THE ADJUSTMENT VOCABULARY TRAVELS, so the app's picker cannot offer a reason the
             * server will refuse. `ADJUSTMENT_EVENTS` and not `EVENTS`: a merchant must not be able
             * to file their own edit as `product_update` and make it look like the product form's.
             */
            'adjustment_reasons' => array_values(StockCorrections::ADJUSTMENT_EVENTS),
            /* So the screen can say whether the history will show anything. A READ. */
            'record_installed' => StockCorrections::available(),
            /*
             * `array_values` SO THIS IS A JSON ARRAY AND NEVER AN OBJECT. `ShipmentPayload::forOrder()`
             * measured that hazard: a PHP array keyed `'0','2'` emits an OBJECT and one keyed
             * `'0','1'` emits an array, so one endpoint handed a client two different JSON types.
             */
            'products' => array_values($rows),
            'page' => (int) $products->currentPage(),
            'per_page' => (int) $products->perPage(),
            'total' => (int) $products->total(),
            'last_page' => (int) $products->lastPage(),
        ], 'stocktake');
    }

    /**
     * `POST api/admin/stocktake/count` — *"I counted the shelf and there are seven."*
     *
     *     store_id   optional; as above.
     *     product_id required.
     *     variant_id optional; absent or `''` means the product itself, which is every simple one.
     *     counted    required; `0` is a real count — an empty shelf — and not a missing value.
     *     shown      required; the figure the merchant was looking at {@see index()}.
     *     note       optional; stored on the correction row, never read back as a control.
     *
     * The order of the five steps is the thing to preserve, and it is the web twin's: the store and
     * the permission come first, then the line is confined, then the figures are read, and only then
     * is anything written — because a refusal cannot undo a write that preceded it.
     */
    public function count(Request $request): JsonResponse
    {
        $resolved = $this->resolve($request, StocktakeController::WRITE_PERMISSION);

        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }

        [$outcome, $model] = $this->line($request, $resolved);

        if ($model === null) {
            return $this->refused($request, $outcome);
        }

        $counted = $this->strictInt($request->input('counted'));
        $shown = $this->strictInt($request->input('shown'));

        /* A NEGATIVE COUNT IS REFUSED AND A NEGATIVE `shown` IS NOT. You cannot have counted minus
           three of anything; but `shown` is only ever compared against the column, and a store whose
           figure really is negative (`INV-009`: negative stock is not available for immediate sale,
           which presumes it can exist) must still be countable back up to zero. */
        if ($counted === null || $counted < 0 || $shown === null) {
            return $this->refused($request, StocktakeOutcomes::NO_COUNT);
        }

        /* THE FIGURE BEFORE, READ FROM THE ROW AND NOT FROM THE REQUEST. The posted `shown` is what
           the merchant saw and is the write's PREDICATE; the correction row must state what was
           really there, or the history answers "9 -> 7" about a row that held 8. */
        $before = $this->currentFigure($model);

        $result = app(ProductStockService::class)->applyCountedStock($model, $counted, $shown);

        if ($result['applied']) {
            $this->record($resolved, $model, $before, $result['remaining'], StockCorrections::EVENT_STOCKTAKE_COUNT, $request);

            return $this->counted($request, $resolved, $model, StocktakeOutcomes::COUNTED);
        }

        if ($result['reason'] === ProductStockService::UNCHANGED) {
            /*
             * A COUNT THAT AGREED IS STILL RECORDED, which is the web twin's decision and its
             * reason: the row says *"the shelf was counted and it agreed"*, a fact about how the
             * stock is managed and exactly the kind the history exists to surface. Recording only
             * the counts that found a discrepancy would tell a merchant looking for *"when did I
             * last count this?"* that they never had.
             */
            $this->record($resolved, $model, $before, $before, StockCorrections::EVENT_STOCKTAKE_COUNT, $request);

            return $this->counted($request, $resolved, $model, StocktakeOutcomes::UNCHANGED);
        }

        return $this->refused(
            $request,
            $result['reason'] === ProductStockService::FIGURE_MOVED
                ? StocktakeOutcomes::FIGURE_MOVED
                : StocktakeOutcomes::NO_COUNT,
            $resolved,
            $model
        );
    }

    /**
     * `POST api/admin/stocktake/adjust` — units were damaged, lost, found or put back.
     *
     *     store_id   optional; as above.
     *     product_id required.
     *     variant_id optional; as above.
     *     delta      required; above or below zero — a move of none is refused by its own constant.
     *     reason     required; one of the read door's `adjustment_reasons`.
     *     note       optional; as above.
     *
     * **THE REASON IS NARROWED TO {@see StockCorrections::ADJUSTMENT_EVENTS} HERE** rather than in the
     * service, which is the web twin's arrangement and that constant's own recorded reason: the
     * service's vocabulary serves every writer, and a merchant must not be able to file their own
     * edit as `product_update` and have it read like the product form's.
     */
    public function adjust(Request $request): JsonResponse
    {
        $resolved = $this->resolve($request, StocktakeController::WRITE_PERMISSION);

        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }

        [$outcome, $model] = $this->line($request, $resolved);

        if ($model === null) {
            return $this->refused($request, $outcome);
        }

        $reason = $request->input('reason');

        if (! is_string($reason) || ! in_array($reason, StockCorrections::ADJUSTMENT_EVENTS, true)) {
            return $this->refused($request, StocktakeOutcomes::NO_REASON, $resolved, $model);
        }

        $delta = $this->strictInt($request->input('delta'));

        if ($delta === null || $delta === 0) {
            return $this->refused($request, StocktakeOutcomes::NO_DELTA, $resolved, $model);
        }

        $before = $this->currentFigure($model);

        $result = app(ProductStockService::class)->adjustStock($model, $delta);

        if ($result['applied']) {
            $this->record($resolved, $model, $before, $result['remaining'], $reason, $request);

            return $this->counted($request, $resolved, $model, StocktakeOutcomes::ADJUSTED);
        }

        return $this->refused(
            $request,
            $result['reason'] === ProductStockService::INSUFFICIENT
                ? StocktakeOutcomes::NOT_ENOUGH_TO_REMOVE
                : StocktakeOutcomes::NO_DELTA,
            $resolved,
            $model
        );
    }

    // =============================================================================================

    /**
     * THE LINE THIS REQUEST MAY WRITE, or a refusal reason and no model.
     *
     * **THIS IS THE WEB TWIN'S METHOD, REASON FOR REASON, AND NOT A SHARED CALL.** It could not be
     * shared without making the web handler's private confinement public, and the two differ in
     * exactly one respect — how an unparseable id is coerced — so what is copied is the ORDER and the
     * two predicates, both of which are asserted on both surfaces.
     *
     * The product read is UNFILTERED on purpose and the `store_id` comparison is the control:
     * `Product` carries a `StoreScope` and is in no `scoped_models` list, so `Product::find($id)`
     * reaches every tenant's catalogue — the S19 stock drain. Keeping *"not yours"* and *"no such
     * product"* as different sentences is deliberate and costs nothing: the service refuses both
     * either way, and a merchant chasing a stale link needs a different answer from one chasing
     * somebody else's product.
     *
     * THE VARIANT READ NAMES `product_id` AND DELIBERATELY NOT `store_id`, which is the opposite of
     * what a reader expects from a write target, so the argument is here rather than inferred.
     * `product_variants.store_id` is nullable (measured) and only the merchant product form fills it,
     * so a legacy or imported variant of THIS merchant's own product carries NULL — keying on that
     * column would make such a variant impossible to count or write off, which is the whole purpose
     * of this door. What proves ownership is the chain: the parent product's `store_id` was compared
     * one statement earlier, and the variant is keyed on `product_id`.
     *
     * @return array{0: string, 1: Product|ProductVariant|null}
     */
    private function line(Request $request, int $storeId): array
    {
        $productId = $this->strictInt($request->input('product_id'));

        if ($productId === null || $productId <= 0) {
            return [StocktakeOutcomes::UNKNOWN_PRODUCT, null];
        }

        $product = Product::query()->whereKey($productId)->first();

        if ($product === null) {
            return [StocktakeOutcomes::UNKNOWN_PRODUCT, null];
        }

        if ((int) $product->store_id !== $storeId) {
            return [StocktakeOutcomes::FOREIGN_PRODUCT, null];
        }

        $variantId = $this->postedVariant($request);

        if ($variantId === null) {
            return [StocktakeOutcomes::UNKNOWN_VARIANT, null];
        }

        if ($variantId === InventoryQuantities::NO_VARIANT) {
            return ['', $product];
        }

        /* NO `store_id` HERE, BY THE ARGUMENT IN THIS METHOD'S DOCBLOCK. */
        $variant = ProductVariant::query()
            ->whereKey($variantId)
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

    /**
     * The correction row — the SAME history the browser writes, under the SAME source.
     *
     * `SOURCE_STOCKTAKE` and not a new `admin_api` source for this path, which is the one judgement
     * worth defending here: `StockCorrections::SOURCES` already distinguishes `SOURCE_ADMIN_API` from
     * `SOURCE_MERCHANT_FORM`, so the obvious symmetry would be a fifth source for *"the stocktake
     * screen, on a phone"*. That would be wrong for the question the history answers. A merchant
     * reading *"why is this 7 and not 9"* needs to know it was a COUNT rather than a catalogue edit;
     * which device the merchant was holding is not part of that answer, and splitting the source
     * would mean a history filtered to `stocktake` silently omitted half the counts.
     *
     * Best-effort by design: {@see StockCorrections::record()} never throws.
     */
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
            /* `auth('web')` NAMED. `custom.auth` logs a token's owner into the guard matching the
               TOKENABLE CLASS, so the default guard here is whatever that was. */
            'actor_id' => auth('web')->id(),
            'note' => is_string($request->input('note')) ? $request->input('note') : null,
        ]);
    }

    /**
     * A SUCCESS THAT CARRIES THE LINE AS IT NOW STANDS.
     *
     * The app re-renders from this rather than from a second request, which is {@see
     * WarehouseApiController::stateAfterWriting()}'s arrangement and for its reason: a client that
     * refetched would show a figure from a later moment than the one it just wrote, and two merchants
     * counting one shelf would each see the other's write appear as if it were their own.
     *
     * **`outcome` TRAVELS ON A SUCCESS TOO, NOT ONLY ON A REFUSAL**, because two of the three
     * successes wrote nothing to the stock column: `UNCHANGED` is a count that agreed. A client
     * branching on `status` alone would tell a merchant their figure had been updated when it had
     * not needed to be — true-sounding, and the opposite of what the screen should say.
     */
    private function counted(Request $request, int $storeId, $model, string $outcome): JsonResponse
    {
        return $this->success(
            $this->stateAfterWriting($storeId, $model, $outcome, $request),
            'stocktake'
        );
    }

    /**
     * A refusal that names its reason in a field as well as in a sentence.
     *
     * **THE CONSTANT IS CARRIED BECAUSE THE SENTENCE IS NOT A PROTOCOL.** A client branching on
     * translated prose breaks the first time a sentence is reworded or read in Arabic, and the
     * alternative this app has already paid for is worse: the segment tier door's first Flutter half
     * wrote the server's sentence into a field no view read, so five different refusals all printed
     * one generic *"could not save"*.
     *
     * **IT DISCLOSES NOTHING THE SENTENCE DOES NOT.** `FOREIGN_PRODUCT` and `UNKNOWN_PRODUCT` are
     * already different sentences on the web screen, so the distinction is on both surfaces either
     * way — and neither is an existence oracle beyond what the browser has published since
     * 2026-12-06.
     *
     * The line is attached when there IS one, which is the case that matters to a merchant: a count
     * refused by `FIGURE_MOVED` is refused precisely because the figure moved, so the app can show
     * the new one and let them count again without a round trip.
     */
    private function refused(Request $request, string $outcome, ?int $storeId = null, $model = null): JsonResponse
    {
        $data = ['outcome' => $outcome];

        if ($storeId !== null && $model !== null) {
            $data = $this->stateAfterWriting($storeId, $model, $outcome, $request);
        }

        return $this->error($data, $this->sentence($request, $outcome));
    }

    /**
     * The line as it now stands, plus the outcome and its sentence.
     *
     * @return array<string, mixed>
     */
    private function stateAfterWriting(int $storeId, $model, string $outcome, Request $request): array
    {
        $isVariant = $model instanceof ProductVariant;
        $productId = $isVariant ? (int) $model->product_id : (int) $model->id;
        $variantId = $isVariant ? (int) $model->id : InventoryQuantities::NO_VARIANT;

        $locale = AdminApiStore::locale($request, $this->principal());

        return [
            'store_id' => $storeId,
            'outcome' => $outcome,
            'message' => StockHoldPayload::phraseFor(StocktakeOutcomes::phrase($outcome), $locale),
            'product_id' => $productId,
            'variant_id' => $variantId,
            'line' => StockHoldPayload::line(
                $productId,
                $variantId,
                $isVariant
                    ? trim((string) ($model->variant ?? '')) ?: (string) ($model->sku ?? '')
                    : (string) ($model->name ?? ''),
                InventoryFigures::forLine(
                    $storeId,
                    $productId,
                    $variantId,
                    InventoryQuantities::reservedAcross($storeId),
                    StockHolds::heldAcross($storeId)
                ),
                $locale
            ),
        ];
    }

    /**
     * A SENTENCE IN THE MERCHANT'S OWN LANGUAGE, WHICH `__()` ON THIS API DOES NOT GIVE.
     *
     * THE DEFECT THIS AVOIDS, MEASURED ON THE DOOR BESIDE THIS ONE: api routes run the `api`
     * middleware group, and `SetLocate` is appended to `web` ONLY (`bootstrap/app.php`), so `__()`
     * on an API controller resolves against `config('app.locale')` — `env('APP_LOCALE', 'en')`, and
     * `.env.example` ships `en`. Every refusal on the warehouse write doors reached an Arabic
     * merchant's phone in ENGLISH until it was fixed the same day they shipped. The web twin calls
     * `__(StocktakeOutcomes::phrase($outcome))` and is correct, because `SetLocate` runs there.
     *
     * THE ENGLISH SENTENCE IS THE TRANSLATION KEY: `resources/lang/ar.json` is keyed by the English
     * text, so what `StocktakeOutcomes::phrase()` returns IS the key and this re-translates it
     * against the locale `AdminApiStore::locale()` resolves — `?lang=` first, then `users.language`.
     */
    private function sentence(Request $request, string $outcome): string
    {
        return StockHoldPayload::phraseFor(
            StocktakeOutcomes::phrase($outcome),
            AdminApiStore::locale($request, $this->principal())
        );
    }

    /**
     * The principal, the store and the permission — or the refusal, as a response.
     *
     * ONE METHOD ALL THREE HANDLERS CALL, which is the web twin's own arrangement and for its reason:
     * three doors evaluating the same gate in three places is three places for the order of the limbs
     * to drift, and the ORDER is the control.
     *
     * @return int|JsonResponse the store id, or the refusal
     */
    private function resolve(Request $request, string $permission)
    {
        /*
         * `auth('web')` NAMED, NOT `auth()`. The default guard is whatever was last signed in, and
         * `custom.auth` logs a `Customer`'s token into `customers` — so a shopper's token reaches
         * this line with `auth()` answering a `Customer`. `instanceof User` on top of the named
         * guard is belt and braces about a PROVIDER: a `Customer` and a `DeliveryBoy` are not
         * Laratrust subjects and `isAbleTo()` on one is a FATAL.
         */
        $principal = $this->principal();

        if (! $principal instanceof User) {
            return $this->refused($request, StocktakeOutcomes::NOT_AUTHORISED);
        }

        $storeId = AdminApiStore::forPrincipal($request, $principal);

        if ($storeId === null) {
            return $this->refused($request, StocktakeOutcomes::NO_STORE);
        }

        if (! StocktakeController::permits($principal, $storeId, $permission)) {
            return $this->refused($request, StocktakeOutcomes::NOT_AUTHORISED);
        }

        return $storeId;
    }

    /** The signed-in merchant, or null. Named guard, one place. */
    private function principal(): ?User
    {
        $principal = auth('web')->user();

        return $principal instanceof User ? $principal : null;
    }

    /**
     * The page asked for, defaulting to the first.
     *
     * `AdminApiStore::integer()` and NOT {@see strictInt()}, which is the opposite choice from the
     * write doors' and is right on a READ: that helper answers null for a non-scalar AND for `<= 0`,
     * and a page of zero and a page of `-1` are both no page.
     */
    private function page(Request $request): int
    {
        return AdminApiStore::integer($request->query('page')) ?? 1;
    }

    /**
     * An integer exactly as a stock figure must be parsed — and deliberately NOT
     * {@see AdminApiStore::integer()}, whose contract is *"null for a non-scalar and for `<= 0`"*.
     *
     * **`0` AND A NEGATIVE ARE BOTH REAL VALUES ON THESE DOORS**, which is why the shared coercion
     * would be a defect in two places at once:
     *
     *   - **`counted = 0` IS AN EMPTY SHELF**, the single most likely count a merchant files after a
     *     write-off. Coerced to null it would be answered *"enter how many units you counted"*.
     *   - **`delta = -3` IS THE WHOLE POINT OF AN ADJUSTMENT.** Three were damaged. Coerced to null,
     *     every removal would be refused and only additions would work.
     *
     * `filter_var` is also what keeps `'5abc'` out — `is_numeric` accepts `'5.9'`, and MySQL coerces
     * `'5abc'` to row 5 in a `WHERE id = ?` comparison (the tenancy skill, §4) — and it answers false
     * for an array, so a JSON body posting `counted: [7]` is refused here rather than reaching the
     * stock engine.
     *
     * @return int|null the integer, or null when the value is not one
     */
    private function strictInt($value): ?int
    {
        if (is_array($value) || is_object($value) || is_bool($value) || $value === null) {
            return null;
        }

        $parsed = filter_var($value, FILTER_VALIDATE_INT);

        return $parsed === false ? null : $parsed;
    }

    /**
     * The posted `variant_id`, with absence meaning the product itself.
     *
     * A NEGATIVE IS REFUSED HERE RATHER THAN COERCED. The web twin treats any non-positive value as
     * *"the product itself"*, which is safe there because its own `line()` then writes the product's
     * figure — but a door that silently retargets a write from a variant to its parent reports a
     * success for a figure the merchant did not name, and on a phone there is no page reload to show
     * them which row moved. `UNKNOWN_VARIANT` is the honest answer to `variant_id=-1`.
     *
     * @return int|null the variant id (0 for "the product itself"), or null when it is unusable
     */
    private function postedVariant(Request $request): ?int
    {
        $posted = $request->input('variant_id');

        if ($posted === null || $posted === '') {
            return InventoryQuantities::NO_VARIANT;
        }

        $variantId = $this->strictInt($posted);

        return ($variantId === null || $variantId < 0) ? null : $variantId;
    }

    /**
     * The variants of one product, each with its own figures.
     *
     * `DB::table()` READ, so a large variant set is not pulled through the model cache. A raw read is
     * safe; CLAUDE.md's hazard is a raw WRITE leaving Eloquent reads stale.
     *
     * `product_id` ONLY AND NOT `store_id`, for the reason {@see line()}'s docblock gives in full.
     * **THIS LIST AND THE WRITE PATH MUST AGREE**: a variant offered a count box here that `line()`
     * then refused would be a dead input, and the reverse would be a figure with no way to reach it.
     *
     * @return array<int, array<string, mixed>>
     */
    private function variantLines(int $storeId, int $productId, array $reserved, array $held, string $locale): array
    {
        $variants = DB::table('product_variants')
            ->where('product_id', $productId)
            ->orderBy('id')
            ->get(['id', 'variant', 'sku']);

        $out = [];

        foreach ($variants as $variant) {
            $label = trim((string) ($variant->variant ?? '')) !== ''
                ? (string) $variant->variant
                : (string) ($variant->sku ?? '');

            $out[] = [
                'variant_id' => (int) $variant->id,
                'label' => $label,
                'line' => StockHoldPayload::line(
                    $productId,
                    (int) $variant->id,
                    $label,
                    InventoryFigures::forLine(
                        $storeId,
                        $productId,
                        (int) $variant->id,
                        $reserved,
                        $held
                    ),
                    $locale
                ),
            ];
        }

        return $out;
    }
}
