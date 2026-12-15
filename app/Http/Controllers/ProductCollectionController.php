<?php

namespace App\Http\Controllers;

use App\Models\Product;
use App\Models\ProductCollection;
use App\Models\ProductCollectionPlacement;
use App\Services\ProductCollectionResolver;
use App\Support\Catalogue\CollectionKind;
use App\Support\Catalogue\CollectionRule;
use App\Support\Catalogue\CollectionSlot;
use App\Support\Catalogue\CollectionSort;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * PRD-006 — MANUAL AND SMART PRODUCT COLLECTIONS, AND THEIR LINK TO A THEME.
 * =================================================================================================
 *
 * The decision text is `docs/development/master-plan/DECISION-ID-REGISTER.md`:
 *
 *     PRD-006  «مجموعات منتجات يدوية وذكية وربطها بالثيمات.»
 *              Manual and smart product collections, and linking them to themes.
 *
 * A MANUAL collection is a list the merchant arranges by hand; a SMART one is a rule set the
 * catalogue is matched against. Both are rows in `product_collections`, distinguished by `kind`,
 * so a merchant can switch one into the other without losing its placements.
 *
 * -------------------------------------------------------------------------------------------------
 * THREE THINGS THIS CONTROLLER DOES THAT ARE NOT THE FRAMEWORK DEFAULT
 * -------------------------------------------------------------------------------------------------
 *
 * 1. EVERY PREDICATE IS WRITTEN OUT. `Product` and `Category` are registered with `StoreScope` and
 *    are NOT in `config/tenancy.php`'s `scoped_models`, so the scope adds no predicate for any
 *    principal — `Product::find($id)` reaches every tenant's catalogue. The three new tables are
 *    deliberately not in that allowlist either, so the same applies to them. Nothing here relies
 *    on a global scope, and the store comes from `getCurrentStore()` — the authenticated
 *    principal — never from `$request->store_id`, which only compares the caller's own two values.
 *
 * 2. NO OPERATOR LIMB, AND THAT IS A MEASURED DECISION RATHER THAN AN OVERSIGHT. The project rule
 *    is that `isAbleTo()` alone refuses the platform operator, so a check must test
 *    `strtolower(trim($user->type)) === 'super admin'` FIRST — but that rule is about how to admit
 *    an operator you mean to admit. Here we do not: `getCurrentStore()` answers a literal `1` for
 *    a `super admin` with no `current_store` ("Default store for super admin",
 *    `app/Helper/helper.php`), and store 1 is a real merchant's store on any populated database.
 *    An operator limb would not open a neutral view; it would write collections into somebody's
 *    live catalogue. `ProductBrandController::create()` records the same decision beside it.
 *    `ProductCollectionScreenTest` pins the refusal so a future limb has to come and read this.
 *
 * 3. REFUSALS ARE DISTINGUISHABLE BY THEIR REASON. "Permission denied." and "Collection not
 *    found." are both a 302 back, and so is a successful write. The flash message is the only
 *    thing that tells a test — or a merchant — which of the three happened.
 *
 * -------------------------------------------------------------------------------------------------
 * WHERE THE PRD-004 CUSTOMISATION PRICE WOULD GO — NOT HERE
 * -------------------------------------------------------------------------------------------------
 *
 * Nothing in this controller prices anything, and nothing should: PRD-004 is another lane's
 * (`PRICE-003`). See `ProductCustomisationController` and `App\Models\ProductCustomisationValue`
 * for the two places the column belongs.
 */
class ProductCollectionController extends Controller
{
    /**
     * The gate, written once.
     *
     * Returns the refusal to hand back, or null when the caller may proceed. A method that needs a
     * store as well calls `storeId()` after this.
     */
    private function refuseUnless(string $permission): ?\Illuminate\Http\RedirectResponse
    {
        $user = auth()->user();

        if (! $user || ! $user->isAbleTo($permission)) {
            return redirect()->back()->with('error', __('Permission denied.'));
        }

        if (! ProductCollectionResolver::available()) {
            return redirect()->back()->with('error', __('Product collections are not available yet.'));
        }

        return null;
    }

    /**
     * A vocabulary's labels, through the translator.
     *
     * THE VOCABULARY CLASSES RETURN RAW ENGLISH ON PURPOSE. `CollectionKind::labels()` and its
     * three siblings are plain static maps with no container behind them, so
     * `tests/Unit/Catalogue/*` can assert them under a bare `PHPUnit\Framework\TestCase`; a
     * `__()` inside them would need a booted application and those tests would die on the first
     * call. The translator is therefore applied HERE, at the edge, which is also where the rest of
     * this codebase applies it.
     *
     * Each English string is itself the key — `resources/lang/en.json` maps every key to the same
     * English text — so this adds a translation without adding a second vocabulary to keep in step.
     *
     * @param  array<string, string>  $labels
     * @return array<string, string>
     */
    private function translated(array $labels): array
    {
        return array_map(static fn (string $label): string => __($label), $labels);
    }

    /** The caller's store, from the caller — never from the request. Null when none resolves. */
    private function storeId(): ?int
    {
        $id = getCurrentStore();

        return $id === null || $id === '' ? null : (int) $id;
    }

    public function index()
    {
        if ($refusal = $this->refuseUnless('Manage Products')) {
            return $refusal;
        }

        $collections = ProductCollectionResolver::forStore($this->storeId())
            ->withCount('products')
            ->get();

        return view('product_collection.index', [
            'collections' => $collections,
            'kinds' => $this->translated(CollectionKind::labels()),
        ]);
    }

    public function create()
    {
        if ($refusal = $this->refuseUnless('Create Product')) {
            return $refusal;
        }

        return view('product_collection.create', $this->formData(null));
    }

    public function store(Request $request)
    {
        if ($refusal = $this->refuseUnless('Create Product')) {
            return $refusal;
        }

        $storeId = $this->storeId();

        if ($storeId === null) {
            return redirect()->back()->with('error', __('No store is selected.'));
        }

        $name = trim((string) $request->input('name'));

        if ($name === '') {
            return redirect()->back()->with('error', __('A collection needs a name.'));
        }

        $collection = ProductCollection::create([
            'store_id' => $storeId,
            'name' => $name,
            'slug' => $this->uniqueSlug($storeId, $name),
            'kind' => CollectionKind::normalise($request->input('kind')) ?? CollectionKind::MANUAL,
            'description' => trim((string) $request->input('description')) ?: null,
            'status' => $request->input('status') ? 1 : 0,
            'rule_match' => CollectionRule::normaliseMatch($request->input('rule_match')),
            'rules' => ProductCollectionResolver::rulesNamingOwnRows(
                $storeId,
                CollectionRule::clean($request->input('rules'))
            ),
            'product_sort' => CollectionSort::normalise($request->input('product_sort')),
            'created_by' => auth()->id(),
        ]);

        ProductCollectionResolver::syncMembership($collection, (array) $request->input('products', []));

        return redirect()->route('product-collection.index')
            ->with('success', __('Collection created.'));
    }

    public function edit($id)
    {
        if ($refusal = $this->refuseUnless('Edit Products')) {
            return $refusal;
        }

        $collection = ProductCollectionResolver::find($this->storeId(), $id);

        if (! $collection) {
            return redirect()->back()->with('error', __('Collection not found.'));
        }

        return view('product_collection.edit', $this->formData($collection));
    }

    public function update(Request $request, $id)
    {
        if ($refusal = $this->refuseUnless('Edit Products')) {
            return $refusal;
        }

        $storeId = $this->storeId();
        $collection = ProductCollectionResolver::find($storeId, $id);

        if (! $collection) {
            return redirect()->back()->with('error', __('Collection not found.'));
        }

        $name = trim((string) $request->input('name'));

        if ($name === '') {
            return redirect()->back()->with('error', __('A collection needs a name.'));
        }

        // The slug is only recomputed when the name really changed, so a merchant renaming a
        // collection back and forth does not accumulate `-2`, `-3` suffixes.
        if ($name !== $collection->name) {
            $collection->slug = $this->uniqueSlug($storeId, $name, (int) $collection->id);
        }

        $collection->name = $name;
        $collection->kind = CollectionKind::normalise($request->input('kind')) ?? $collection->kind;
        $collection->description = trim((string) $request->input('description')) ?: null;
        $collection->status = $request->input('status') ? 1 : 0;
        $collection->rule_match = CollectionRule::normaliseMatch($request->input('rule_match'));
        $collection->rules = ProductCollectionResolver::rulesNamingOwnRows(
            $storeId,
            CollectionRule::clean($request->input('rules'))
        );
        $collection->product_sort = CollectionSort::normalise($request->input('product_sort'));
        $collection->save();

        ProductCollectionResolver::syncMembership($collection, (array) $request->input('products', []));

        return redirect()->route('product-collection.index')
            ->with('success', __('Collection updated.'));
    }

    public function destroy($id)
    {
        if ($refusal = $this->refuseUnless('Delete Products')) {
            return $refusal;
        }

        $collection = ProductCollectionResolver::find($this->storeId(), $id);

        if (! $collection) {
            return redirect()->back()->with('error', __('Collection not found.'));
        }

        // Through the relation and the model, so the pivot rows go and the caches flush with them.
        $collection->products()->detach();
        $collection->placements()->delete();
        $collection->delete();

        return redirect()->route('product-collection.index')
            ->with('success', __('Collection deleted.'));
    }

    /**
     * THE THEME LINK. Replaces this collection's placements for ONE theme, leaving other themes'
     * alone — a merchant editing their active theme's home page must not silently clear the
     * arrangement they built for a theme they are about to switch back to.
     *
     * `theme_id` is a caller-supplied string and is NOT a tenant key: it names a theme folder
     * (`stylique`, `techzonix`, …), of which every store has the same set, so it is validated
     * against the installed themes rather than against the store. The STORE still comes from the
     * collection row.
     */
    public function placements(Request $request, $id)
    {
        if ($refusal = $this->refuseUnless('Edit Products')) {
            return $refusal;
        }

        $storeId = $this->storeId();
        $collection = ProductCollectionResolver::find($storeId, $id);

        if (! $collection) {
            return redirect()->back()->with('error', __('Collection not found.'));
        }

        $theme = $this->knownTheme($request->input('theme_id'));

        if ($theme === null) {
            return redirect()->back()->with('error', __('That theme is not installed.'));
        }

        $headings = (array) $request->input('heading', []);
        $position = 0;

        ProductCollectionPlacement::query()
            ->where('store_id', (int) $collection->store_id)
            ->where('collection_id', (int) $collection->id)
            ->where('theme_id', $theme)
            ->delete();

        foreach ((array) $request->input('slots', []) as $slot) {
            $known = CollectionSlot::normalise($slot);

            if ($known === null) {
                continue;
            }

            $heading = trim((string) ($headings[$known] ?? ''));

            ProductCollectionPlacement::create([
                'store_id' => (int) $collection->store_id,
                'collection_id' => (int) $collection->id,
                'theme_id' => $theme,
                'slot' => $known,
                'position' => $position++,
                'status' => 1,
                'heading' => $heading !== '' ? $heading : null,
            ]);
        }

        return redirect()->back()->with('success', __('Theme placement saved.'));
    }

    // ---------------------------------------------------------------------------------------------
    // Form data
    // ---------------------------------------------------------------------------------------------

    /**
     * Everything both forms need, with every list filtered to this store.
     *
     * The product picker reads `products.store_id` explicitly for the reason at the top of this
     * file, and so do the four rule-reference lists — `Category` has no working scope either.
     *
     * @return array<string, mixed>
     */
    private function formData(?ProductCollection $collection): array
    {
        $storeId = $this->storeId();

        $products = Product::query()
            ->where('products.store_id', (int) $storeId)
            ->orderBy('products.name')
            ->pluck('products.name', 'products.id');

        $references = [];

        foreach (CollectionRule::tables() as $field => $table) {
            $references[$field] = \DB::table($table)
                ->where('store_id', (int) $storeId)
                ->orderBy('name')
                ->pluck('name', 'id');
        }

        return [
            'collection' => $collection,
            'products' => $products,
            'chosen' => $collection ? $collection->products()->pluck('products.id')->all() : [],
            'kinds' => $this->translated(CollectionKind::labels()),
            'sorts' => $this->translated(CollectionSort::labels()),
            'slots' => $this->translated(CollectionSlot::labels()),
            'themes' => $this->installedThemes(),
            'ruleFields' => $this->translated(CollectionRule::fieldLabels()),
            'ruleOperators' => CollectionRule::operators(),
            'ruleOperatorLabels' => $this->translated(CollectionRule::operatorLabels()),
            'ruleReferences' => $references,
            'placements' => $collection
                ? $collection->placements()->orderBy('theme_id')->orderBy('position')->get()
                : collect(),
        ];
    }

    /**
     * A slug that is unique WITHIN THE STORE, because the unique key is `(store_id, slug)`.
     *
     * The loop asks the table rather than catching a duplicate-key error, because the grammars
     * inherit `$transactions = false` and a failed insert inside a multi-statement write would
     * leave the earlier statements applied.
     */
    private function uniqueSlug(?int $storeId, string $name, ?int $ignore = null): string
    {
        $base = Str::slug($name) ?: 'collection';
        $slug = $base;
        $n = 1;

        while (
            ProductCollection::query()
                ->where('store_id', (int) $storeId)
                ->where('slug', $slug)
                ->when($ignore !== null, fn ($q) => $q->where('id', '!=', $ignore))
                ->exists()
        ) {
            $slug = $base . '-' . (++$n);
        }

        return $slug;
    }

    /**
     * The themes really installed, as slugs.
     *
     * There is no `themes` TABLE in this product — `stores.theme_id` and `theme_customizes.theme_id`
     * hold a folder name — so the installed set is the directory listing, with the configured
     * default guaranteed to be in it. A merchant whose store has an empty `theme_id` renders
     * `config('theme.active')`'s views, so that one must always be offered.
     *
     * @return list<string>
     */
    private function installedThemes(): array
    {
        $default = (string) config('theme.active', 'stylique');
        $found = [];

        foreach (glob(base_path('themes/*'), GLOB_ONLYDIR) ?: [] as $dir) {
            $found[] = basename($dir);
        }

        if (! in_array($default, $found, true)) {
            $found[] = $default;
        }

        sort($found);

        return $found;
    }

    /** The posted theme, if it is one of the installed ones. Null otherwise — a safe set, not a filter. */
    private function knownTheme($theme): ?string
    {
        $theme = is_string($theme) ? trim($theme) : '';

        return in_array($theme, $this->installedThemes(), true) ? $theme : null;
    }
}
