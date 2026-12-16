#!/usr/bin/env python3
"""`PRD-005` -- the mutation roster for the restored flexible selection.

The slice closes the one element of the directive's own journey that was missing: what a
PARTIALLY-FILLED selection looks like after `ProductBundle::refusalForSelection()` declines it.
Before it, `BundleSelectionController::refuse()` carried no input and
`bundle-selector.blade.php` re-rendered every quantity at its `min`.

TWO DEFENSIVE NORMALISATIONS IN `selectionForRedisplay()` ARE DELIBERATELY NOT IN THIS ROSTER, and
are named here rather than left silently out: the `is_numeric()` filter and
`REDISPLAY_MAX_MEMBERS`. Neither has shopper-facing behaviour to assert -- the view casts the
restored value with `(int)`, so a non-numeric renders as `0` whether or not the controller dropped
it, and no bundle this project renders approaches the ceiling. They bound what enters the SESSION,
which is a size argument and not a rendering one. The key-shape guard beside them IS asserted,
because `(int) "7abc"` is `7` and that one DOES change which box fills in.
"""
import os
import sys

sys.path.insert(0, os.path.join(os.path.dirname(os.path.abspath(__file__))))

from mutate import Mutation, run, check  # noqa: E402

CTRL = 'app/Http/Controllers/BundleSelectionController.php'
VIEW = 'resources/views/front_end/pages/bundle-selector.blade.php'
TEST = 'tests/Feature/Storefront/ShopperBundleSelectorTest.php'

MUTATIONS = [
    Mutation(
        name='1. the refusal carries no input back, as it did before this slice',
        path=CTRL,
        old="""        return redirect()->back()
            ->withInput(['selection' => $this->selectionForRedisplay($selection)])
            ->with('error', BundleRefusalMessages::forReason($reason, $bundle, $selection, $names));""",
        new="""        return redirect()->back()
            ->with('error', BundleRefusalMessages::forReason($reason, $bundle, $selection, $names));""",
        test_file=TEST,
        filter='test_a_refused_partial_selection_comes_back_with_the_shoppers_own_quantities',
    ),
    Mutation(
        name='2. the number input ignores the restored map and renders the definition default',
        path=VIEW,
        old="""                                                   value="{{ $ssChosenQuantities[(int) $ssMember['product_id']] ?? $ssMember['min'] }}\"""",
        new="""                                                   value="{{ $ssMember['min'] }}\"""",
        test_file=TEST,
        filter='test_a_refused_partial_selection_comes_back_with_the_shoppers_own_quantities',
    ),
    Mutation(
        name='3. the readout is computed separately from the controls it describes',
        path=VIEW,
        old="""                                {{ __('Items chosen: :count', ['count' => $ssChosenCount]) }}""",
        new="""                                {{ __('Items chosen: :count', ['count' => collect($ssBundleOffer['members'])->where('offerable', true)->where('min', '>', 0)->count()]) }}""",
        test_file=TEST,
        filter='test_a_refused_partial_selection_comes_back_with_the_shoppers_own_quantities',
    ),
    Mutation(
        name='4. a fixed member is restored too, so the badge and the input disagree',
        path=VIEW,
        old="""                                $ssChosenQuantities[$ssCountId] = $ssFlexibleOffer
                                    ? (int) old('selection.' . $ssCountId, $ssCountMember['min'])
                                    : (int) $ssCountMember['min'];""",
        new="""                                $ssChosenQuantities[$ssCountId] = (int) old('selection.' . $ssCountId, $ssCountMember['min']);""",
        test_file=TEST,
        filter='test_a_refusal_does_not_move_a_fixed_members_stated_quantity',
    ),
    Mutation(
        name='5. the restored map is read under a key no member posts',
        path=VIEW,
        old="""                                    ? (int) old('selection.' . $ssCountId, $ssCountMember['min'])""",
        new="""                                    ? (int) old('selection.q' . $ssCountId, $ssCountMember['min'])""",
        test_file=TEST,
        filter='test_a_refused_partial_selection_comes_back_with_the_shoppers_own_quantities',
    ),
    Mutation(
        name='6. a key that is merely int-CASTABLE is accepted, so a mangled key fills a real box',
        path=CTRL,
        old="""            if ((string) $id !== trim((string) $productId) || $id <= 0) {""",
        new="""            if ($id <= 0) {""",
        test_file=TEST,
        filter='test_a_selection_key_that_is_not_a_product_id_restores_nothing',
    ),
    Mutation(
        name='7. the restore becomes the Arabic store\'s English sentence',
        path=VIEW,
        old="""                                {{ __('Items chosen: :count', ['count' => $ssChosenCount]) }}""",
        new="""                                Items chosen: {{ $ssChosenCount }}""",
        test_file=TEST,
        filter='test_an_arabic_store_restores_the_selection_in_arabic',
    ),
    Mutation(
        name='8. the member row lays out horizontally by default, which overflows a phone',
        path=VIEW,
        old="""<li class="bg-white border border-gray-200 rounded-md p-3 flex flex-col sm:flex-row sm:items-center gap-3">""",
        new="""<li class="bg-white border border-gray-200 rounded-md p-3 flex flex-row sm:items-center gap-3">""",
        test_file=TEST,
        filter='test_the_selector_lays_out_mobile_first_with_no_fixed_pixel_width',
    ),
    Mutation(
        name='9. a fixed pixel width is introduced inside the selector',
        path=VIEW,
        old="""                                            <input type="number" id="{{ $ssInputId }}"
                                                   class="form-input w-20 text-center ss-bundle-qty""",
        new="""                                            <input type="number" id="{{ $ssInputId }}" style="width:640px"
                                                   class="form-input w-20 text-center ss-bundle-qty""",
        test_file=TEST,
        filter='test_the_selector_lays_out_mobile_first_with_no_fixed_pixel_width',
    ),
]

if __name__ == '__main__':
    # `sys.exit`: the registered-roster gate reads this status, and a bare `check(...)`
    # threw it away -- a dead anchor printed "proves NOTHING" into a gate that read 0.
    if '--check' in sys.argv:
        sys.exit(check(MUTATIONS))

    sys.exit(run(MUTATIONS, command=['vendor/bin/phpunit']))
