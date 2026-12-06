<?php

namespace App\Http\Controllers;

use App\Models\Product;
use App\Services\StockHolds;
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
 * **IT CAN NOW STOP A SALE, AND IT COULD NOT UNTIL 2026-12-06.** This section read:
 *
 *     **IT CANNOT MAKE OR BREAK A SALE.** `products.product_stock` stays the single authoritative
 *     sellable total and `ProductStockService`'s conditional `UPDATE ... WHERE product_stock >= ?`
 *     stays the only gate that decides whether a sale proceeds. Neither reads the ledger. A hold
 *     changes what the MERCHANT is told is free to commit and what the NEXT hold may claim — so the
 *     worst a mistake here can do is make the shop look more committed than it is, which the
 *     merchant fixes by releasing the hold on this same screen. A screen that could stop a checkout
 *     would be a stock business-rule change on live data, which `CLAUDE.md` §2 reserves to the
 *     owner.
 *
 * The last sentence was the correct reason and it is the one that changed: the coordinator ruled on
 * 2026-12-06 that *"a ledger that records reservations and never prevents a second sale of the same
 * unit is a reporting feature wearing a reservation's name"*, which is the owner-level decision that
 * paragraph was waiting for. A hold now refuses a checkout, as a PER-STORE policy whose default is
 * decided by holder type — {@see StockHolds::BINDING_POLICIES} and {@see bindingPolicy()}.
 *
 * SO THE CONSEQUENCE OF A MISTAKE HERE IS LARGER THAN IT WAS, which is why this screen states the
 * two figures separately: what is PROMISED, and what will REFUSE a sale. A merchant who cannot tell
 * those apart cannot tell a shop that is sold out from a shop that is frozen by a stale promise.
 * What has NOT changed is the escape: expiry is evaluated on read with no sweep, so a stuck or
 * orphaned hold stops binding the moment it lapses, and releasing it here is still immediate.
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
             * `INV-002`, 2026-12-06 — THE BINDING POLICY, AND THE FIGURE THAT MAKES IT READABLE.
             *
             * The coordinator's ruling made a hold refuse a sale, which means this screen is now a
             * control over whether the shop can sell and not only a ledger. So the policy is shown
             * and changeable here, where the holds are, rather than buried in store settings: a
             * merchant looking at four promised units has to be able to see, in the same view,
             * whether those four will stop a shopper.
             *
             * `bindingHeld` IS A DIFFERENT FIGURE FROM `held` AND BOTH ARE SHOWN. `held` is what
             * is promised; this is what will refuse a sale. For the default policy they are equal
             * today, and on `BINDS_NOTHING` the second is empty while the first is not -- which is
             * exactly the state a merchant must be able to recognise, because the screen would
             * otherwise look identical to a store whose reservations are enforced.
             */
            'bindingPolicy' => StockHolds::bindingPolicyFor($storeId),
            'bindingPolicies' => StockHolds::BINDING_POLICIES,
            'bindingHeld' => StockHolds::bindingHeldAcross($storeId),
        ]);
    }

    /**
     * SET WHETHER A RESERVATION STOPS A SALE IN THIS STORE — the coordinator's ruling of 2026-12-06.
     *
     * `Edit Products`, THE SAME WRITE PERMISSION {@see store()} AND {@see release()} CARRY — and it
     * was `Manage Products` in the first draft of this method, which is this class's own documented
     * read permission. That would have let a read-only member change whether the shop may sell: a
     * store moved to {@see StockHolds::BINDS_ALL} refuses checkouts over every promise including a
     * basket's, and one moved to {@see StockHolds::BINDS_NOTHING} sells units already promised to a
     * paid order. It is the most consequential write on this screen, not the least.
     *
     * AND NOT A NEW PERMISSION NAME, for the reason the class docblock gives: Laratrust can grant
     * only a permission some row exists for, so gating on an invented name is a permanent 403 for
     * every existing merchant rather than a tighter control.
     *
     * A REFUSAL IS KEYED ON ITS REASON. Every door here answers 302, so *"that is not a policy
     * this platform knows"* must not be the same sentence as *"no store is selected"*.
     */
    public function bindingPolicy(Request $request): RedirectResponse
    {
        [$refusal, $storeId] = $this->gate('Edit Products');

        if ($refusal) {
            return $refusal;
        }

        if ($storeId === null) {
            return redirect()->back()->with('error', __('No store is selected.'));
        }

        /*
         * ITS OWN TWO ARMS RATHER THAN `answer()`, and the reason is that method's own rule.
         * `rememberBindingPolicy()` returns `MALFORMED` for a word outside the vocabulary, and so
         * does `place()` for a broken hold -- so `answer()`'s `default` arm says *"give a product,
         * a quantity and what the units are for"*, which is a true sentence about a different form.
         * One constant, two meanings, and the merchant can act on only one of them.
         */
        $outcome = StockHolds::rememberBindingPolicy($storeId, $request->input('binding_policy'), auth()->id());

        return $outcome === ''
            ? redirect()->back()->with(
                'success',
                __('Saved. This store now decides whether a reservation stops a sale as you asked.')
            )
            : redirect()->back()->with(
                'error',
                __('Choose one of the listed options for what a reservation does to a sale.')
            );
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
            return redirect()->back()->with('error', __('Reserved stock is not available on this installation.'));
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
            return redirect()->back()->with('error', __('That reservation no longer exists.'));
        }

        if ((int) $row->store_id !== $storeId) {
            return redirect()->back()->with('error', __('That reservation is not in your store.'));
        }

        StockHolds::release($storeId, $row->holder_type, $row->holder_id, $row->line_key);

        return redirect()->back()->with('success', __('Stock released.'));
    }

    // ---------------------------------------------------------------------------------------------

    /** One sentence per reason. See {@see store()}. */
    private function answer(string $outcome, string $success): RedirectResponse
    {
        return match ($outcome) {
            '' => redirect()->back()->with('success', $success),
            StockHolds::LEDGER_UNAVAILABLE => redirect()->back()
                ->with('error', __('Reserved stock is not available on this installation.')),
            StockHolds::UNKNOWN_PRODUCT => redirect()->back()
                ->with('error', __('That product no longer exists.')),
            StockHolds::FOREIGN_PRODUCT => redirect()->back()
                ->with('error', __('That product is not in your store.')),
            StockHolds::UNKNOWN_VARIANT => redirect()->back()
                ->with('error', __('That option does not belong to that product.')),
            StockHolds::NOT_ENOUGH_AVAILABLE => redirect()->back()
                ->with('error', __('You do not have that many units free to reserve.')),
            StockHolds::NO_EXPIRY => redirect()->back()
                ->with('error', __('Say when the reservation ends.')),
            StockHolds::EXPIRY_IN_THE_PAST => redirect()->back()
                ->with('error', __('Choose a date that has not already passed.')),
            StockHolds::EXPIRY_TOO_FAR_AHEAD => redirect()->back()
                ->with('error', __('A reservation cannot be kept that long.')),
            StockHolds::UNKNOWN_HOLDER_TYPE => redirect()->back()
                ->with('error', __('Choose what the units are being held for.')),
            default => redirect()->back()
                ->with('error', __('Give a product, a quantity and what the units are for.')),
        };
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
