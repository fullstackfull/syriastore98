<?php

namespace App\Http\Controllers;

use App\Models\Product;
use App\Support\Tenancy\OperatorStoreSelection;
use App\Services\ProductComplements;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PRD-005` — THE MERCHANT'S COMPLEMENTARY-PRODUCTS SCREEN («منتجات مكملة»).
 * =================================================================================================
 *
 * The decision text, from `docs/development/master-plan/MASTER-PRODUCT-PLAN-v1.0-BASE.md` §04-A:
 *
 *     PRD-005  «باقات ثابتة ومرنة ومنتجات مكملة.»
 *              Fixed and flexible bundles, and COMPLEMENTARY PRODUCTS.
 *
 * Only the third noun is built here. Fixed bundles are `packages/workdo/BundleProduct`, already
 * contained host-side; FLEXIBLE bundles and bundle PRICING are reserved to the owner on the matrix
 * row and nothing in this file touches either. No price is read, written or displayed by this
 * screen — a suggestion is a suggestion, and the shopper buys the suggested product as an ordinary
 * line at its ordinary price.
 *
 * -------------------------------------------------------------------------------------------------
 * WHICH REQUEST KEY EACH HANDLER READS, STATED RATHER THAN IMPLIED
 * -------------------------------------------------------------------------------------------------
 *
 * `Request::__get` reads `all()` BEFORE route parameters, so `$request->product` would resolve to a
 * POSTED BODY KEY when both exist — a guard that authorises one row while the handler mutates
 * another is not a guard. Every id this controller acts on is therefore a METHOD ARGUMENT
 * (`$productId`, `$complementId`), which is the route parameter and which no body key can change.
 * The only thing read from the body is the candidate on {@see store()} and the position map on
 * {@see reorder()}, and both go to the service, which re-checks ownership of whatever they name.
 *
 * -------------------------------------------------------------------------------------------------
 * TENANCY AND THE GATE
 * -------------------------------------------------------------------------------------------------
 *
 * `Product` registers `StoreScope` and is NOT in `config/tenancy.php`'s `scoped_models`, so the
 * scope adds no predicate for any principal: route-model binding on `{product}` would hand over any
 * tenant's product, which is the S19 stock drain. Every handler resolves the product with an
 * explicit `products.store_id` predicate taken from `getCurrentStore()` — the authenticated
 * principal — and never from request input.
 *
 * THERE IS NO OPERATOR LIMB, for the reason `ProductCollectionController` records: `getCurrentStore()`
 * answers a literal `1` for a `super admin` with no `current_store`, and store 1 is a real
 * merchant's store, so an operator limb here would be a door into one tenant's catalogue rather
 * than a bypass of a permission. The platform operator has no business curating a merchant's
 * suggestions.
 *
 * The permissions are `Manage Products` (read) and `Edit Products` (write) — EXISTING seeded names,
 * not new ones. `.claude/skills/store-syria-laravel-tenancy` §1: a permission no row exists for can
 * be held by no role, so gating on a new name is a permanent 403.
 */
class ProductComplementController extends Controller
{
    /** @return array{0: ?RedirectResponse, 1: ?int} the refusal (if any) and the caller's store */
    private function gate(string $permission): array
    {
        $user = auth()->user();

        if (! $user || ! $user->isAbleTo($permission)) {
            return [redirect()->back()->with('error', __('Permission denied.')), null];
        }

        if (! ProductComplements::available()) {
            return [
                redirect()->back()->with('error', __('Complementary products are not available yet.')),
                null,
            ];
        }

        /*
         * THE OPERATOR WHO HAS CHOSEN NOTHING IS REFUSED HERE, NOT GIVEN STORE 1. Added at
         * integration 2026-12-05 after an independent authorization review.
         *
         * `getCurrentStore()` returns a HARD-CODED `1` for `users.type == 'super admin'`
         * (`app/Helper/helper.php`, the `// Default store for super admin` arm), and store 1 is a
         * real merchant's shop. The permission limb above refuses the operator TODAY -- measured:
         * `Utility::addNewData()`'s `$superadminNewPermission` grants 29 names and neither
         * `Manage Products` nor `Edit Products` is among them, and `User` does not override
         * Laratrust's `isAbleTo` -- but that is a property of a GRANT SET, which is data. Ticking
         * either permission on the `super admin` role in the role editor, or any future edit to
         * that list, would make this door read store 1's whole catalogue and WRITE what store 1's
         * public shop front advertises.
         *
         * A write door refuses rather than narrowing: `OperatorStoreSelection::NO_STORE` is right
         * for a REPORT, which reads zero rows and keeps its shape, but here it would insert rows
         * keyed on a store that does not exist. The report half of this same feature already uses
         * `reportStoreId()`; one diff should not hold two answers to the same question.
         */
        if (OperatorStoreSelection::unchosen()) {
            OperatorStoreSelection::logRefusal('ProductComplementController::' . $permission);

            return [redirect()->back()->with('error', __('Select a store before editing complementary products.')), null];
        }

        return [null, $this->storeId()];
    }

    /**
     * The caller's store, from the caller.
     *
     * Reached only after `gate()` has refused an unchosen operator, so `getCurrentStore()`'s
     * hard-coded `1` arm cannot be the value this returns.
     */
    private function storeId(): ?int
    {
        $id = getCurrentStore();

        return $id === null || $id === '' ? null : (int) $id;
    }

    /**
     * This store's product with this id, or null.
     *
     * NOT route-model binding, and not `Product::find()`. Both would answer with another tenant's
     * product, because `Product` is outside `scoped_models`.
     */
    private function product($id, ?int $storeId): ?Product
    {
        $key = filter_var($id, FILTER_VALIDATE_INT);

        if ($key === false || $key <= 0 || $storeId === null) {
            return null;
        }

        return Product::query()
            ->where('products.store_id', $storeId)
            ->where('products.id', $key)
            ->first();
    }

    public function index($productId)
    {
        [$refusal, $storeId] = $this->gate('Manage Products');

        if ($refusal) {
            return $refusal;
        }

        $product = $this->product($productId, $storeId);

        if (! $product) {
            return redirect()->back()->with('error', __('Product not found.'));
        }

        return view('product_complement.index', [
            'product' => $product,
            'chosen' => ProductComplements::chosenFor($storeId, $product->id),
            'candidates' => ProductComplements::candidatesFor($storeId, $product->id),
            'maximum' => ProductComplements::MAX_PER_PRODUCT,
        ]);
    }

    public function store(Request $request, $productId): RedirectResponse
    {
        [$refusal, $storeId] = $this->gate('Edit Products');

        if ($refusal) {
            return $refusal;
        }

        $product = $this->product($productId, $storeId);

        if (! $product) {
            return redirect()->back()->with('error', __('Product not found.'));
        }

        $outcome = ProductComplements::add($storeId, $product->id, $request->input('complement_product_id'));

        return $this->answer($outcome);
    }

    public function destroy($productId, $complementId): RedirectResponse
    {
        [$refusal, $storeId] = $this->gate('Edit Products');

        if ($refusal) {
            return $refusal;
        }

        $product = $this->product($productId, $storeId);

        if (! $product) {
            return redirect()->back()->with('error', __('Product not found.'));
        }

        return $this->answer(ProductComplements::remove($storeId, $product->id, $complementId));
    }

    public function reorder(Request $request, $productId): RedirectResponse
    {
        [$refusal, $storeId] = $this->gate('Edit Products');

        if ($refusal) {
            return $refusal;
        }

        $product = $this->product($productId, $storeId);

        if (! $product) {
            return redirect()->back()->with('error', __('Product not found.'));
        }

        return $this->answer(ProductComplements::reorder($storeId, $product->id, $request->input('positions')));
    }

    /**
     * One sentence per OUTCOME, because the outcomes are different facts.
     *
     * `CLAUDE.md` §1: a refusal assertion must be keyed on the REASON — a gateless handler's own
     * "not found" branch is also a 302, so a 302 from a missing row and a 302 from a gate are the
     * same status and opposite facts. The same applies to a merchant reading the screen: "that
     * product is not in your store" and "it is already on the list" are things they can act on,
     * and a single "could not add" is not.
     */
    private function answer(string $outcome): RedirectResponse
    {
        return match ($outcome) {
            ProductComplements::ADDED => redirect()->back()
                ->with('success', __('Complementary product added.')),
            ProductComplements::REMOVED => redirect()->back()
                ->with('success', __('Complementary product removed.')),
            ProductComplements::REORDERED => redirect()->back()
                ->with('success', __('Complementary product order saved.')),
            ProductComplements::ITSELF => redirect()->back()
                ->with('error', __('A product cannot be its own complementary product.')),
            ProductComplements::NOT_THIS_STORE => redirect()->back()
                ->with('error', __('That product is not in your store.')),
            ProductComplements::ALREADY_CHOSEN => redirect()->back()
                ->with('error', __('That product is already a complementary product here.')),
            ProductComplements::FULL => redirect()->back()
                ->with('error', __('This product already has the maximum number of complementary products.')),
            ProductComplements::NOT_CHOSEN => redirect()->back()
                ->with('error', __('That product is not a complementary product here.')),
            ProductComplements::UNAVAILABLE => redirect()->back()
                ->with('error', __('Complementary products are not available yet.')),
            default => redirect()->back()->with('error', __('Please choose a product.')),
        };
    }
}
