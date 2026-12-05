<?php

namespace App\Http\Controllers;

use App\Models\Product;
use App\Services\Commerce\ProductBundleDefinitions;
use App\Support\Commerce\ProductBundle;
use App\Support\Tenancy\OperatorStoreSelection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * OWNER DECISION `J62` (`PRD-005`, `GAP-184`) — THE MERCHANT'S SCREEN FOR COMPOSING A BUNDLE.
 * =================================================================================================
 *
 * The decision text, from `docs/development/master-plan/MASTER-PRODUCT-PLAN-v1.0-BASE.md` §04-A:
 *
 *     PRD-005  «باقات ثابتة ومرنة ومنتجات مكملة.»
 *              FIXED AND FLEXIBLE BUNDLES, and complementary products.
 *
 * The first two nouns are what this file serves. `J62` landed the definition layer
 * ({@see ProductBundle}), the selection limits, the refusal vocabulary and the integration with the
 * EXISTING pricing engine — all mutation-proved — and left a merchant with no way to reach any of
 * it. Its own disposition table says so: *"a merchant UI for composing a bundle — not built. The
 * vendored module owns the bundle screens and must not be edited; a first-party editor is its own
 * slice."* This is that slice, and it adds no pricing arithmetic of any kind: the ruling's words are
 * *"Do not create a second pricing engine"*, so this screen names WHICH rule prices a bundle and
 * never what the price comes to.
 *
 * -------------------------------------------------------------------------------------------------
 * THE ONE THING A HELPFUL CONTROLLER WOULD DESTROY, AND WHY {@see store()} IS WRITTEN THIS WAY
 * -------------------------------------------------------------------------------------------------
 *
 * `ProductBundle::fromArray()` returns NULL for a definition with an implicit bound — a flexible
 * bundle with no stated `select_max`, a member with no stated `min` — and it does that on purpose:
 * the ruling's word is EXPLICIT, and a default would make *"choose three"* mean whatever the default
 * happened to be. `flexibleFrom()` therefore uses `array_key_exists` and not `??`, so that an
 * explicit `0` minimum is ACCEPTED while an ABSENT one is refused; those two readings differ here,
 * because a flexible bundle's optional member has a real minimum of zero.
 *
 * So {@see definitionFrom()} is a STRICT PASS-THROUGH. It copies a key only when the posted form
 * actually carried it ({@see Request::has()}, which is key-existence and not truthiness) and it
 * fills in NOTHING. A controller that supplied the missing bound would leave every test in
 * {@see \Tests\Feature\Commerce\ProductBundleComposerScreenTest} green except the one written for
 * exactly this — because the definition it stored would be *valid*, just not the merchant's.
 *
 * An empty text input is not a missing one: a browser posts `''`, and `ProductBundle::quantity('')`
 * refuses it. That is the behaviour wanted, and it is the reason this controller does not validate
 * the numbers itself — one refusal, in one place, which the engine and the storefront already share.
 *
 * -------------------------------------------------------------------------------------------------
 * WHICH REQUEST KEY EACH HANDLER READS, STATED RATHER THAN IMPLIED
 * -------------------------------------------------------------------------------------------------
 *
 * `Request::__get` reads `all()` BEFORE route parameters, so `$request->product` would resolve to a
 * POSTED BODY KEY when both exist — and a guard that authorises one row while the handler mutates
 * another is not a guard. The parent product is therefore a METHOD ARGUMENT (`$productId`), which is
 * the route parameter and which no body key can change. Everything read from the body is the
 * definition itself, and the definition goes to `ProductBundleDefinitions::remember()`, which
 * re-checks the store of every product and of the pricing rule it names.
 *
 * -------------------------------------------------------------------------------------------------
 * TENANCY AND THE GATE
 * -------------------------------------------------------------------------------------------------
 *
 * `Product` registers `StoreScope` and is NOT in `config/tenancy.php`'s `scoped_models`, so the
 * scope adds NO PREDICATE FOR ANY PRINCIPAL: route-model binding on `{product}` would hand over any
 * tenant's product, which is the S19 stock drain. Every handler resolves the parent with an explicit
 * `products.store_id` predicate taken from `getCurrentStore()` — the authenticated principal — and
 * never from request input.
 *
 * THERE IS NO OPERATOR LIMB, for the reason `ProductComplementController` records: `getCurrentStore()`
 * answers a literal `1` for a `super admin` with no `current_store`, and store 1 is a real merchant's
 * store, so an operator limb would be a door into one tenant's catalogue rather than a bypass of a
 * permission. A WRITE door refuses rather than narrowing — `OperatorStoreSelection::NO_STORE` is
 * right for a report, which reads zero rows and keeps its shape, but here it would store a
 * definition keyed on a store that does not exist.
 *
 * THE OPERATOR WHO **HAS** CHOSEN A STORE IS A RECORDED RESIDUAL AND NOT A HOLE THIS SCREEN OPENED.
 * `gate()` refuses only `OperatorStoreSelection::unchosen()`. A `super admin` who has switched
 * `users.current_store` to a merchant's store — `StoreController` deliberately skips the ownership
 * predicate for that type, audited as `operator_store_switched` — and who also holds `Edit Products`
 * would write definitions into that merchant's catalogue. That is inherited platform behaviour,
 * identical to `ProductComplementController`, and the operator holds neither product permission by
 * default (`Utility::addNewData()`'s `$superadminNewPermission` grants 29 names and neither is among
 * them). It is stated here so it is not later mistaken for something this slice closed, and so the
 * next reader does not add an operator limb believing it to be the gap.
 *
 * The permissions are `Manage Products` (read) and `Edit Products` (write) — EXISTING seeded names,
 * not new ones. `.claude/skills/store-syria-laravel-tenancy` §1: Laratrust runs with
 * `permissions_as_gates => false`, so `@can()` and `$user->can()` are ALWAYS false here and the
 * check must be `isAbleTo()`; and a permission no row exists for can be held by no role, so gating
 * on a new name would be a permanent 403.

 * -------------------------------------------------------------------------------------------------
 * WHAT THE INDEPENDENT REVIEW OF THIS SLICE FOUND, AND WHY IT IS WORTH RECORDING HERE
 * -------------------------------------------------------------------------------------------------
 *
 * The authorization/tenancy review found **no cross-tenant read or write** on any of the three
 * handlers. What it did find was one LIVE defect and three controls nothing measured, and the shape
 * is the reportable part: three of them were in code this slice ADDED, and each was invisible to a
 * suite that was already green.
 *
 *   1. `ProductBundleDefinitions::forget()` wrote the document unconditionally with a `null` owner,
 *      so the first DELETE for a store with no `settings` row was a NOT NULL violation —
 *      **confirmed by execution**, fixed there, and now driven by
 *      `test_removing_a_bundle_from_a_product_that_has_none_is_not_an_error`.
 *   2. `rulesFor()`'s `store_id` predicate was correct and had **no instrument**, and
 *      `product_bundle/pricing_rule.blade.php` was rendered by NO test at all, because `rulesFor()`
 *      answers `[]` unless `product_pricing_rules` exists and only a POST case created it.
 *   3. {@see destroy()}'s permission was unmeasured: the roster drove the string on {@see store()}
 *      only, so gating the remove door on `Manage Products` left every case green.
 *
 * A MUTATION ROSTER MEASURES THE TESTS, so a door with no test has no mutation either and the
 * roster's own completeness proves nothing about it. `tests/Support/bin/mutate-j62-bundle-composer.py`
 * now carries twelve: eleven caught, one declared survivor with its equivalence argument beside it.
 */
class ProductBundleDefinitionController extends Controller
{
    public function __construct(private ?ProductBundleDefinitions $definitions = null)
    {
        $this->definitions = $definitions ?: new ProductBundleDefinitions();
    }

    /** @return array{0: ?RedirectResponse, 1: ?int} the refusal (if any) and the caller's store */
    private function gate(string $permission): array
    {
        $user = auth()->user();

        if (! $user || ! $user->isAbleTo($permission)) {
            return [redirect()->back()->with('error', __('Permission denied.')), null];
        }

        if (OperatorStoreSelection::unchosen()) {
            OperatorStoreSelection::logRefusal('ProductBundleDefinitionController::' . $permission);

            return [redirect()->back()->with('error', __('Select a store before editing bundles.')), null];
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

        return view('product_bundle.index', [
            'product' => $product,
            'bundle' => $this->definitions->forProduct($storeId, $product->id),
            'candidates' => $this->candidates($storeId, $product->id),
            'rules' => $this->definitions->rulesFor($storeId),
        ]);
    }

    /**
     * Every OTHER product of this store, for the member chooser.
     *
     * Explicitly predicated on `products.store_id` for the reason above, and the parent is excluded
     * here as well as refused below: a bundle of a product with itself is not a thing a merchant
     * should have to be told about twice.
     */
    private function candidates(?int $storeId, int $parentId)
    {
        if ($storeId === null) {
            return collect();
        }

        return Product::query()
            ->where('products.store_id', $storeId)
            ->where('products.id', '!=', $parentId)
            ->orderBy('products.name')
            ->get(['products.id', 'products.name']);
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

        $definition = $this->definitionFrom($request);

        if (in_array($product->id, ProductBundle::fromArray($definition)?->productIds() ?? [], true)) {
            return redirect()->back()->with('error', __('A product cannot be a member of its own bundle.'));
        }

        return $this->answer(
            $this->definitions->remember($storeId, $product->id, $definition, auth()->id())
        );
    }

    public function destroy($productId): RedirectResponse
    {
        [$refusal, $storeId] = $this->gate('Edit Products');

        if ($refusal) {
            return $refusal;
        }

        $product = $this->product($productId, $storeId);

        if (! $product) {
            return redirect()->back()->with('error', __('Product not found.'));
        }

        $outcome = $this->definitions->forget($storeId, $product->id);

        return $outcome === ''
            ? redirect()->back()->with('success', __('Bundle removed.'))
            : $this->answer($outcome);
    }

    /**
     * THE POSTED FORM, COPIED AND NOT COMPLETED.
     *
     * A key appears in the returned definition only if the request carried it. `has()` is
     * key-existence, not truthiness, so a merchant who typed `0` into a member's minimum gets a
     * real zero and a merchant who left the box out gets nothing — which is the distinction
     * `ProductBundle::flexibleFrom()`'s `array_key_exists` was written to preserve and the one this
     * controller must not erase. Nothing here supplies a bound, a quantity or a kind.
     *
     * Only the fields of the POSTED KIND are read, so switching the form from fixed to flexible
     * cannot leave a stale `members` array in the stored document.
     */
    private function definitionFrom(Request $request): array
    {
        $kind = $request->input('kind');
        $definition = ['kind' => is_string($kind) ? $kind : null];

        if ($kind === ProductBundle::FIXED) {
            if (is_array($members = $request->input('members'))) {
                $definition['members'] = $this->rows($members, ['product_id', 'quantity']);
            }
        } elseif ($kind === ProductBundle::FLEXIBLE) {
            if (is_array($eligible = $request->input('eligible'))) {
                $definition['eligible'] = $this->rows($eligible, ['product_id', 'min', 'max']);
            }

            foreach (['select_min', 'select_max'] as $bound) {
                if ($request->has($bound)) {
                    $definition[$bound] = $request->input($bound);
                }
            }
        }

        if ($request->has('pricing_rule_id')) {
            $definition['pricing_rule_id'] = $request->input('pricing_rule_id');
        }

        return $definition;
    }

    /**
     * The posted member rows, carrying only the keys the row actually had.
     *
     * A row with no `product_id` at all is dropped rather than passed on as a refusal, because the
     * member chooser renders a blank row for the merchant to fill in and an untouched blank row is
     * not an error. A row with a product and a MISSING bound is kept, so it is refused.
     *
     * @param  array<int|string, mixed>  $rows
     * @param  array<int, string>  $keys
     * @return array<int, array<string, mixed>>
     */
    private function rows(array $rows, array $keys): array
    {
        $out = [];

        foreach ($rows as $row) {
            if (! is_array($row)) {
                $out[] = $row;

                continue;
            }

            /*
             * `?? ''` AND NOT `array_key_exists` HERE, AND THE TWO DIFFER BY ONE READING THAT
             * MATTERS: an absent `product_id` and a blank one are the SAME untouched row, and a
             * literal `0` is neither -- it is a product id that does not exist, so it is kept and
             * refused. This is the opposite choice from the BOUNDS above, deliberately: a bound's
             * absence is a fact about the merchant's intent, a member's absence is an empty row.
             */
            if (($row['product_id'] ?? '') === '') {
                continue;
            }

            $kept = [];

            foreach ($keys as $key) {
                if (array_key_exists($key, $row)) {
                    $kept[$key] = $row[$key];
                }
            }

            $out[] = $kept;
        }

        return $out;
    }

    /**
     * One sentence per REFUSAL REASON, because the reasons are different facts.
     *
     * `CLAUDE.md` §1: a refusal assertion must be keyed on the REASON — a gateless handler's own
     * "not found" branch is also a 302, so a 302 from a missing row and a 302 from a gate are the
     * same status and opposite facts. The same applies to the merchant reading the screen: "that
     * product is not in your store" and "you did not say how many may be chosen" are things they can
     * act on, and a single "could not save" is not.
     */
    private function answer(string $outcome): RedirectResponse
    {
        return match ($outcome) {
            '' => redirect()->back()->with('success', __('Bundle saved.')),
            ProductBundleDefinitions::FOREIGN_PRODUCT => redirect()->back()
                ->with('error', __('One of those products is not in your store.')),
            ProductBundleDefinitions::UNKNOWN_PRODUCT => redirect()->back()
                ->with('error', __('One of those products no longer exists.')),
            ProductBundleDefinitions::FOREIGN_PRICING_RULE => redirect()->back()
                ->with('error', __('That pricing rule is not available in your store.')),
            default => redirect()->back()
                ->with('error', __('State every limit: which products, how many of each, and how many may be chosen.')),
        };
    }
}
