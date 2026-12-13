#!/usr/bin/env python3
"""
OWNER DECISION `J62` (`PRD-005`, `GAP-184`) — THE MERCHANT'S BUNDLE COMPOSER, REVERTED SEVEN WAYS.

`ProductBundleComposerScreenTest` is green. This script is the project's second check: revert each
half of the implementation and confirm the suite notices. The skill's rule catches a test that never
ran; ours catches a test that passes for the wrong reason, which is the one that has actually bitten
here — and this slice has two places where a test would stay green against WRONG behaviour.

THE TWO THAT MATTER MOST, because neither is a bug a status code could show:

  * THE DEFAULTED BOUND. `ProductBundle::fromArray()` returns null for an implicit bound because the
    ruling's word is EXPLICIT: a default would make "choose three" mean whatever the default happened
    to be. A controller that filled the bound in would store a VALID definition, so every other case
    in the file stays green. Mutation 1 is that controller.

  * THE MISSING STORE PREDICATE. `Product` registers `StoreScope` and is NOT in
    `config/tenancy.php`'s `scoped_models`, so the scope adds no predicate for any principal and
    `Product::find()` answers with any tenant's row. Mutation 5 is the handler written the obvious
    way, and it is the S19 stock drain's exact shape.

AND ONE THAT IS A VIEW, so the Blade mtime hazard applies: `shutil.copy` does not preserve mtime, so
copy-then-move-back leaves the compiled view newer than the restored source and the NEXT run renders
the mutation. `mutate.py` restores the mtime and runs `view:clear`; this is recorded here because the
reading it corrupts looks like a pass.
"""

import sys

sys.path.insert(0, 'tests/Support/bin')

from mutate import Mutation, run  # noqa: E402

CONTROLLER = 'app/Http/Controllers/ProductBundleDefinitionController.php'
SERVICE = 'app/Services/Commerce/ProductBundleDefinitions.php'
BUNDLE = 'app/Support/Commerce/ProductBundle.php'
ROW = 'resources/views/product/action.blade.php'
VIEW = 'resources/views/product_bundle/index.blade.php'
ARABIC = 'resources/lang/ar.json'
TEST = 'tests/Feature/Commerce/ProductBundleComposerScreenTest.php'

MUTATIONS = [
    Mutation(
        name='the controller HELPFULLY fills in a bound the merchant did not state',
        path=CONTROLLER,
        old="""            foreach (['select_min', 'select_max'] as $bound) {
                if ($request->has($bound)) {
                    $definition[$bound] = $request->input($bound);
                }
            }""",
        new="""            $definition['select_min'] = $request->input('select_min', 1);
            $definition['select_max'] = $request->input('select_max', count($definition['eligible'] ?? []));""",
        test_file=TEST,
        filter='test_a_flexible_bundle_with_an_implicit_bound_is_refused_rather_than_defaulted',
    ),
    Mutation(
        name='a product may be a member of its own bundle',
        path=CONTROLLER,
        old="""        if (in_array($product->id, ProductBundle::fromArray($definition)?->productIds() ?? [], true)) {
            return redirect()->back()->with('error', __('A product cannot be a member of its own bundle.'));
        }

""",
        new='',
        test_file=TEST,
        filter='test_a_product_cannot_be_a_member_of_its_own_bundle',
    ),
    Mutation(
        name='the WRITE is gated on the READ permission',
        path=CONTROLLER,
        old="""        [$refusal, $storeId] = $this->gate('Edit Products');

        if ($refusal) {
            return $refusal;
        }

        $product = $this->product($productId, $storeId);

        if (! $product) {
            return redirect()->back()->with('error', __('Product not found.'));
        }

        $definition = $this->definitionFrom($request);""",
        new="""        [$refusal, $storeId] = $this->gate('Manage Products');

        if ($refusal) {
            return $refusal;
        }

        $product = $this->product($productId, $storeId);

        if (! $product) {
            return redirect()->back()->with('error', __('Product not found.'));
        }

        $definition = $this->definitionFrom($request);""",
        test_file=TEST,
        filter='test_a_merchant_without_the_write_permission_cannot_compose_one',
    ),
    Mutation(
        name='the operator who has chosen no store is given store 1 instead of refused',
        path=CONTROLLER,
        old="""        if (OperatorStoreSelection::unchosen()) {
            OperatorStoreSelection::logRefusal('ProductBundleDefinitionController::' . $permission);

            return [redirect()->back()->with('error', __('Select a store before editing bundles.')), null];
        }

""",
        new='',
        test_file=TEST,
        filter='test_an_operator_who_has_chosen_no_store_is_refused',
    ),
    Mutation(
        name='the parent product is resolved by route-model binding\'s shape instead of a store predicate',
        path=CONTROLLER,
        old="""        return Product::query()
            ->where('products.store_id', $storeId)
            ->where('products.id', $key)
            ->first();""",
        new='        return Product::find($key);',
        test_file=TEST,
        filter='test_another_stores_product_cannot_even_be_opened',
    ),
    Mutation(
        name='the same missing predicate, measured against the WRITE instead of the read',
        path=CONTROLLER,
        old="""        return Product::query()
            ->where('products.store_id', $storeId)
            ->where('products.id', $key)
            ->first();""",
        new='        return Product::find($key);',
        test_file=TEST,
        filter='test_another_stores_product_cannot_be_given_a_bundle',
        # DECLARED SURVIVOR, and the argument is why the READ case above had to be written.
        #
        # The write is defended TWICE. `ProductBundleDefinitions::remember()` passes the parent
        # through `refusalForOwnership()` along with every member, so a handler that resolved
        # another tenant's parent is refused with `FOREIGN_PRODUCT` and stores nothing under either
        # store's key -- which is what the write test asserts, and it is TRUE either way. The test
        # is not weak; the behaviour is genuinely unreachable through that door.
        #
        # What it cannot do is say WHICH guard refused, and CLAUDE.md records why that matters: a
        # refusal assertion keyed on the outcome rather than the REASON reads the same for a gate
        # and for a handler's own not-found branch. The read path has no second guard, so it is
        # where the predicate is measurable. This entry exists so that the day `remember()`'s
        # parent check is narrowed, the harness says so by reporting this as WRONGLY-CAUGHT instead
        # of leaving a silent hole.
        expected='survives',
    ),
    Mutation(
        name='the entry point is dropped from the product row',
        path=ROW,
        old="""<a href="{{ route('product-bundle.index', $product->id) }}" class="ss-btn ss-btn--sm ss-btn--icon ss-btn--ghost\"""",
        new="""<a href="{{ route('product.edit', $product->id) }}" class="ss-btn ss-btn--sm ss-btn--icon ss-btn--ghost\"""",
        test_file=TEST,
        filter='test_the_screen_is_reachable_from_the_product_row',
    ),
    Mutation(
        name='the screen renders a member\'s MINIMUM into both of its boxes',
        path=BUNDLE,
        old="""        return $this->bounds[$productId] ?? ['min' => 0, 'max' => 0];""",
        new="""        $min = $this->bounds[$productId]['min'] ?? 0;

        return ['min' => $min, 'max' => $min];""",
        test_file=TEST,
        filter='test_the_screen_renders_back_the_definition_already_stored',
    ),
    #
    # ── THE FOUR AN INDEPENDENT AUTHORIZATION REVIEW ADDED ─────────────────────────────────────
    #
    # The review read the slice rather than ran it and found one LIVE defect plus three controls
    # that nothing measured. Three of the four mutations below could not have been written before
    # the cases they drive existed, which is the point: a mutation roster measures the tests, so a
    # door with no test has no mutation either and the roster's own completeness says nothing.
    #
    Mutation(
        name='forget() writes unconditionally again (the NOT NULL 500, and the junk {} row)',
        path=SERVICE,
        old="""        if (! array_key_exists((string) $product, $document)) {
            return '';
        }

""",
        new='',
        test_file=TEST,
        filter='test_removing_a_bundle_from_a_product_that_has_none_is_not_an_error',
    ),
    Mutation(
        name='writeDocument() stops falling back to the acting user for a new row',
        path=SERVICE,
        old="""        if ($owner === false || $owner < 1) {
            $owner = filter_var(auth()->id(), FILTER_VALIDATE_INT);
        }

""",
        new='',
        test_file='tests/Feature/Commerce/ProductBundleDefinitionTenancyTest.php',
        filter='test_a_first_write_with_no_named_owner_still_stamps_one',
    ),
    Mutation(
        name='the REMOVE door is gated on the read permission',
        path=CONTROLLER,
        old="""        [$refusal, $storeId] = $this->gate('Edit Products');

        if ($refusal) {
            return $refusal;
        }

        $product = $this->product($productId, $storeId);

        if (! $product) {
            return redirect()->back()->with('error', __('Product not found.'));
        }

        $outcome = $this->definitions->forget($storeId, $product->id);""",
        new="""        [$refusal, $storeId] = $this->gate('Manage Products');

        if ($refusal) {
            return $refusal;
        }

        $product = $this->product($productId, $storeId);

        if (! $product) {
            return redirect()->back()->with('error', __('Product not found.'));
        }

        $outcome = $this->definitions->forget($storeId, $product->id);""",
        test_file=TEST,
        filter='test_a_merchant_without_the_write_permission_cannot_remove_one',
    ),
    Mutation(
        name="the pricing-rule chooser loses its store predicate (every tenant's rules listed)",
        path=SERVICE,
        old="""        $rows = $this->pricingRuleReader()
            ->newQuery()
            ->where('store_id', $store)
            ->orderBy('id')
            ->get();""",
        new="""        $rows = $this->pricingRuleReader()
            ->newQuery()
            ->orderBy('id')
            ->get();""",
        test_file=TEST,
        filter='test_the_pricing_rule_chooser_lists_only_this_stores_rules',
    ),
    #
    # ── AND THE TWO THAT MEASURE THE OTHER LANGUAGE ────────────────────────────────────────────
    #
    # `__()` FALLS BACK TO THE KEY, so a missing Arabic entry is not an error anywhere: the screen
    # renders the English key, which reads correctly in English BY ACCIDENT because the key is
    # English. Only an Arabic reader would ever find it, and this slice added 52 keys.
    #
    Mutation(
        name="the Arabic entry for one of the two bundle kinds is dropped",
        path=ARABIC,
        old='    "Flexible bundle": "حزمة مرنة",',
        new='    "Flexible bundle__withdrawn": "حزمة مرنة",',
        test_file=TEST,
        filter='test_the_composer_renders_in_arabic_with_no_untranslated_label',
    ),
    Mutation(
        name='the composer uses a physical direction that does not flip for Arabic',
        path=VIEW,
        old='<dl class="ss-deflist mb-0">',
        new='<dl class="ss-deflist mb-0 text-left">',
        test_file=TEST,
        filter='test_the_composer_markup_carries_no_physical_direction_and_no_bare_literal',
    ),
]

if __name__ == '__main__':
    sys.exit(run(MUTATIONS))
