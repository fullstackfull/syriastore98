<?php

namespace App\Http\Controllers;

use App\Models\Product;
use App\Services\Commerce\HoldBindingPreference;
use App\Services\StockHolds;
use App\Support\Commerce\HoldBindingPolicy;
use App\Support\Commerce\InventoryQuantities;
use App\Support\Tenancy\OperatorStoreSelection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * MASTER PLAN `INV-002` — THE MERCHANT'S SCREEN FOR RESERVED STOCK: WHAT IS PROMISED, TO WHOM, AND
 * UNTIL WHEN.
 * =================================================================================================
 *
 * «مصدر موحد للكميات الفعلية والمحجوزة والمتاحة.» — *a single source for actual, reserved and
 * available quantities*, §04-B.
 *
 * {@see StockHolds} records what the ledger is and what it deliberately is not. This is the door
 * onto it, and the reason it exists at all: a ledger with no screen is a set of rows a merchant
 * cannot see, cannot end, and will eventually be refused orders because of.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT THIS SCREEN CANNOT DO
 * -------------------------------------------------------------------------------------------------
 *
 * **IT CANNOT MAKE OR BREAK A SALE.** `products.product_stock` stays the single authoritative
 * sellable total and `ProductStockService`'s conditional `UPDATE ... WHERE product_stock >= ?` stays
 * the only gate that decides whether a sale proceeds. Neither reads the ledger. A hold changes what
 * the MERCHANT is told is free to commit and what the NEXT hold may claim — so the worst a mistake
 * here can do is make the shop look more committed than it is, which the merchant fixes by releasing
 * the hold on this same screen. A screen that could stop a checkout would be a stock business-rule
 * change on live data, which `CLAUDE.md` §2 reserves to the owner.
 *
 * -------------------------------------------------------------------------------------------------
 * WHICH REQUEST KEY EACH HANDLER READS
 * -------------------------------------------------------------------------------------------------
 *
 * `Request::__get` reads `all()` BEFORE route parameters, so `$request->hold` would resolve to a
 * POSTED BODY KEY when both exist — and a guard that authorises one row while the handler mutates
 * another is not a guard. {@see release()} takes the hold as a METHOD ARGUMENT, which is the route
 * parameter and which no body key can change. {@see store()} reads the product, quantity, holder and
 * expiry from the body, and `StockHolds::place()` re-checks the product's store before writing.
 *
 * -------------------------------------------------------------------------------------------------
 * TENANCY AND THE GATE
 * -------------------------------------------------------------------------------------------------
 *
 * `Manage Products` (read) and `Edit Products` (write) — EXISTING seeded names from
 * `Utility::addNewData()`, the same pair `BackorderPolicyController` uses, because this is the same
 * merchant doing the same job on the same screen. Laratrust runs with `permissions_as_gates => false`
 * so `@can()` is ALWAYS false here and the check is `isAbleTo()`; a permission no row exists for can
 * be held by no role, so gating on a new name would be a permanent 403.
 *
 * `Product` registers `StoreScope` and is NOT in `config/tenancy.php`'s `scoped_models`, so the
 * scope adds NO predicate for ANY principal: the explicit `store_id` predicates here are the whole
 * tenancy control, and route-model binding is deliberately not used for either parameter.
 *
 * THERE IS NO OPERATOR LIMB, for the reason `ProductBundleDefinitionController` records:
 * `getCurrentStore()` answers a literal `1` for a `super admin` with no `current_store`, and store 1
 * is a real merchant's store — so an operator limb on a WRITE door would be a door into one tenant's
 * catalogue rather than a bypass of a permission.
 */
class StockHoldController extends Controller
{
    /** How many products the placing form offers, and how many holds the list shows. */
    private const PER_PAGE = 25;

    /** @return array{0: ?RedirectResponse, 1: ?int} */
    private function gate(string $permission): array
    {
        $user = auth()->user();

        if (! $user || ! $user->isAbleTo($permission)) {
            return [redirect()->back()->with('error', __('Permission denied.')), null];
        }

        if (OperatorStoreSelection::unchosen()) {
            OperatorStoreSelection::logRefusal('StockHoldController::' . $permission);

            return [redirect()->back()->with('error', __('Select a store before reserving stock.')), null];
        }

        $id = getCurrentStore();

        return [null, $id === null || $id === '' ? null : (int) $id];
    }

    public function index()
    {
        [$refusal, $storeId] = $this->gate('Manage Products');

        if ($refusal) {
            return $refusal;
        }

        if ($storeId === null) {
            return redirect()->back()->with('error', __('No store is selected.'));
        }

        $holds = StockHolds::live($storeId, self::PER_PAGE * 4);

        /*
         * THE NAMES ARE LOOKED UP IN ONE QUERY, scoped to the store. A hold whose product has since
         * been deleted keeps its row — the ledger joins nothing, by design — so the screen prints
         * the line key rather than a blank, and the merchant can still release it.
         */
        $names = $holds->isEmpty()
            ? []
            : DB::table('products')
                ->where('store_id', $storeId)
                ->whereIn('id', $holds->pluck('product_id')->unique()->all())
                ->pluck('name', 'id')
                ->all();

        return view('stock_hold.index', [
            'holds' => $holds,
            'names' => $names,
            'products' => Product::where('store_id', $storeId)
                ->orderBy('name')
                ->paginate(self::PER_PAGE),
            'held' => StockHolds::heldAcross($storeId),
            'holderTypes' => StockHolds::MERCHANT_HOLDER_TYPES,
            'maxDays' => StockHolds::MAX_DAYS,
            /*
             * SAID ON THE SCREEN RATHER THAN ASSUMED. The ledger's migration is development-and-test
             * only, so on an installation without it every figure is zero — and *"nothing is held"*
             * and *"this installation cannot hold anything"* are different facts. `StockMovement`
             * carries the same distinction for the same `D-15` reason.
             */
            'ledgerInstalled' => StockHolds::available(),
            /*
             * `D-05` — WHETHER THIS STORE'S RESERVATIONS BIND ITS SALE GATE, PER HOLDER TYPE.
             *
             * Complete rather than only what the merchant has chosen, so the form can render every
             * row with its live answer and a merchant who has never opened this screen sees the
             * DEFAULTS they are actually running under rather than a set of empty controls. That
             * distinction is the whole reason `HoldBindingPreference::forStore()` fills the gaps
             * instead of returning a sparse document.
             */
            'binding' => HoldBindingPreference::forStore($storeId),
            'bindingChoices' => HoldBindingPolicy::CHOICES,
            /* So the form can say, per row, whether the merchant is looking at their own decision
               or at the default. A merchant told *"binding"* with no indication that they never
               chose it cannot tell a setting from a policy. */
            'bindingDefaults' => array_combine(
                StockHolds::MERCHANT_HOLDER_TYPES,
                array_map(
                    static fn (string $type): string => HoldBindingPolicy::defaultFor($type),
                    StockHolds::MERCHANT_HOLDER_TYPES
                )
            ),
        ]);
    }

    /**
     * `D-05` — RECORD WHETHER THIS STORE'S RESERVATIONS BIND ITS SALE GATE.
     *
     * `Edit Products` and not `Manage Products`, which is the same split the two write doors beside
     * this one use: reading what is held is a view of the catalogue, and changing whether a hold can
     * refuse a shopper's order is an edit to what the shop will sell.
     *
     * **THE FORM POSTS ONLY THE TYPES IT RENDERED**, and `HoldBindingPreference::remember()` refuses
     * a type outside the vocabulary rather than dropping it, so a hand-made request naming a holder
     * type this screen does not offer is answered instead of half-applied. A screen that silently
     * ignores a field is a screen a merchant believes they have configured.
     */
    public function binding(Request $request): RedirectResponse
    {
        [$refusal, $storeId] = $this->gate('Edit Products');

        if ($refusal) {
            return $refusal;
        }

        if ($storeId === null) {
            return redirect()->back()->with('error', __('No store is selected.'));
        }

        $posted = $request->input('binding');

        $outcome = HoldBindingPreference::remember(
            $storeId,
            is_array($posted) ? $posted : null,
            /* THE OWNER STAMPED ON A NEW `settings` ROW, from the authenticated principal and never
               from the request. `auth('web')` is NAMED because the default guard is whatever was
               last signed in and a visitor holds a `web` and a `customers` session at once. */
            auth('web')->id()
        );

        return $outcome === ''
            ? redirect()->back()->with('success', __('Your reservation setting has been saved.'))
            : redirect()->back()->with('error', __('Choose whether reserved units can be sold.'));
    }

    /**
     * Promise units to something.
     *
     * The refusal sentences are one per reason, because the reasons are different facts and a
     * merchant can act on only one of them: every door here answers 302, so *"that is not your
     * product"* and *"you do not have that many free"* are the same status and opposite facts.
     */
    public function store(Request $request): RedirectResponse
    {
        [$refusal, $storeId] = $this->gate('Edit Products');

        if ($refusal) {
            return $refusal;
        }

        if ($storeId === null) {
            return redirect()->back()->with('error', __('No store is selected.'));
        }

        $holderType = (string) $request->input('holder_type');

        /*
         * ONLY THE TWO A MERCHANT PLACES BY HAND. `cart_line` and `unpaid_order` are in the ledger's
         * vocabulary for a shopper-side producer that does not exist yet, and accepting them here
         * would let a merchant mint a hold that a cart event would later release out from under them.
         */
        if (! in_array($holderType, StockHolds::MERCHANT_HOLDER_TYPES, true)) {
            return redirect()->back()->with('error', __('Choose what the units are being held for.'));
        }

        $outcome = StockHolds::place([
            'store_id' => $storeId,
            'product_id' => $request->input('product_id'),
            'variant_id' => $request->input('variant_id'),
            'quantity' => $request->input('quantity'),
            'holder_type' => $holderType,
            'holder_id' => $request->input('holder_id'),
            'expires_at' => $request->input('expires_at'),
            /* THE OWNER COMES FROM THE AUTHENTICATED PRINCIPAL AND NEVER FROM THE BODY. A
               caller-supplied owner would be a record of whoever the caller named. */
            'held_by' => auth()->id(),
            'note' => $request->input('note'),
        ]);

        return $this->answer($outcome, __('Stock reserved.'));
    }

    /**
     * End one hold.
     *
     * `$holdId` IS THE ROUTE PARAMETER — see the class docblock. The row is read store-scoped first
     * and then released BY ITS OWN HOLDER AND LINE, so the release goes through the same keyed path
     * every automatic release uses rather than a second one keyed on a row id.
     */
    public function release(Request $request, $holdId): RedirectResponse
    {
        [$refusal, $storeId] = $this->gate('Edit Products');

        if ($refusal) {
            return $refusal;
        }

        if ($storeId === null) {
            return redirect()->back()->with('error', __('No store is selected.'));
        }

        if (! StockHolds::available()) {
            return redirect()->back()->with('error', __(StockHolds::refusalPhrase(StockHolds::LEDGER_UNAVAILABLE)));
        }

        /*
         * ASK ABOUT THE ROW, NOT THE VALUE. The lookup carries NO store filter, so another store's
         * hold is refused AS another store's rather than reported as missing — two different facts,
         * and only one of them is something the merchant can do anything about.
         *
         * It goes through the service rather than `DB::table()` here: `INV-002` asks for ONE source
         * for the reserved quantity, and `StockHolds::rowById()` is where the id is validated and
         * the ledger's absence is answered. A raw read in this file was a second place naming the
         * table, which is what the census refused.
         */
        $row = StockHolds::rowById($holdId);

        if ($row === null) {
            return redirect()->back()->with('error', __(StockHolds::refusalPhrase(StockHolds::NOTHING_TO_RELEASE)));
        }

        if ((int) $row->store_id !== $storeId) {
            return redirect()->back()->with('error', __(StockHolds::refusalPhrase(StockHolds::FOREIGN_HOLD)));
        }

        StockHolds::release($storeId, $row->holder_type, $row->holder_id, $row->line_key);

        return redirect()->back()->with('success', __('Stock released.'));
    }

    // ---------------------------------------------------------------------------------------------

    /**
     * One sentence per reason. See {@see store()}.
     *
     * **THE TEN SENTENCES MOVED TO {@see StockHolds::refusalPhrase()} ON 2026-12-06**, when the API
     * place door needed the same vocabulary: a `match` here and a second one there is how the
     * merchant's browser and their phone come to describe one refusal differently. This method now
     * chooses only between success and refusal; which refusal it is, the service says. The same
     * change and the same reason as the holder-type phrases.
     */
    private function answer(string $outcome, string $success): RedirectResponse
    {
        if ($outcome === '') {
            return redirect()->back()->with('success', $success);
        }

        return redirect()->back()->with('error', __(StockHolds::refusalPhrase($outcome)));
    }

    /**
     * The merchant-facing figure for one line, so the form can say what is free before they ask.
     *
     * Delegates to the single source rather than subtracting anything here, which is the rule the
     * whole slice turns on: one place computes `available`.
     */
    public static function freeToCommit(int $storeId, int $productId, array $held = []): int
    {
        return (int) InventoryQuantities::forProduct(
            $storeId,
            $productId,
            InventoryQuantities::NO_VARIANT,
            $held
        )['available'];
    }

    /**
     * HOW MANY UNITS ARE PROMISED BEYOND WHAT IS NOW RECORDED, or zero.
     *
     * **THE IMPORTER DISPOSITION, MADE VISIBLE.** A catalogue write sets `products.product_stock`
     * absolutely — the merchant's own product form and both channel importers do — so a merchant
     * correcting 10 down to 2 with 5 units promised now holds more than they have. The holds are
     * deliberately NOT trimmed: a hold is their record of a promise to a named person and nothing
     * reconstructs it. What `available` does in that case is clamp to zero, which is honest and
     * also silent, because *"0 free"* reads the same as *"nothing is promised"*.
     *
     * So this figure exists to produce a SENTENCE on the screen. It is computed by
     * {@see InventoryQuantities::forProduct()} beside the figure it contradicts, not here: a
     * subtraction in a controller is how a reservation ledger starts disagreeing with itself.
     */
    public static function overCommitted(int $storeId, int $productId, array $held = []): int
    {
        return (int) InventoryQuantities::forProduct(
            $storeId,
            $productId,
            InventoryQuantities::NO_VARIANT,
            $held
        )['over_committed'];
    }
}
