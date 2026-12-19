#!/usr/bin/env python3
"""`PRD-003` -- the mutation roster for the shopper's end of product personalisation.

The customisation tables shipped on 2026-12-05 with a merchant screen and NO shopper surface:
`ProductCustomisations::record()` had zero callers in `app/`. This roster covers the slice that
gave a shopper a way to answer a field -- the door, the writer's own gate, the line-identity rule,
the server-side variant resolution, the refusal sentences and the view's two suppressions.

Each mutation restores a shape that was either the pre-slice behaviour or a plausible
simplification of the new code. A survivor means the corresponding case asserts something weaker
than it reads.
"""
import os
import sys

sys.path.insert(0, os.path.join(os.path.dirname(os.path.abspath(__file__))))

from mutate import Mutation, run, check  # noqa: E402

WRITER = 'app/Http/Controllers/CartController.php'
DOOR = 'app/Http/Controllers/ProductPersonalisationController.php'
SERVICE = 'app/Services/ProductCustomisations.php'
COMBINATION = 'app/Support/Catalogue/VariantCombination.php'
OFFER = 'app/Support/Catalogue/PersonalisationOffer.php'
MESSAGES = 'app/Support/Catalogue/CustomisationRefusalMessages.php'
DETAIL = 'resources/views/front_end/pages/product-detail.blade.php'
FORM = 'resources/views/front_end/pages/product-personalisation.blade.php'
TEST = 'tests/Feature/Storefront/ShopperPersonalisationFormTest.php'

MUTATIONS = [
    # ---------------------------------------------------------------------------------------------
    # the writer: the control, reachable from every door
    # ---------------------------------------------------------------------------------------------
    Mutation(
        name='1. the writer stops gating on the judgement (the pre-slice behaviour)',
        path=WRITER,
        old="""        if ($ssCustomisationErrors !== []) {
            Log::warning('product_cart: refused an unacceptable product personalisation', [""",
        new="""        if (false) {
            Log::warning('product_cart: refused an unacceptable product personalisation', [""",
        test_file=TEST,
        filter='test_the_basket_writer_itself_refuses_an_unanswered_required_field',
    ),
    Mutation(
        name='2. the writer never records the answers (the table stays empty)',
        path=WRITER,
        old="""        ProductCustomisations::record($store->id, $product->id, $cart->id, $ssCustomisationAnswers);""",
        new="""        // removed""",
        test_file=TEST,
        filter='test_an_answered_field_reaches_the_basket_with_the_line',
    ),
    Mutation(
        name='3. the answers are recorded against the wrong line',
        path=WRITER,
        old="""        ProductCustomisations::record($store->id, $product->id, $cart->id, $ssCustomisationAnswers);""",
        new="""        ProductCustomisations::record($store->id, $product->id, 999999, $ssCustomisationAnswers);""",
        test_file=TEST,
        filter='test_an_answer_posted_to_the_writer_is_recorded_too',
    ),
    Mutation(
        name='4. the line-identity limb goes away, so two engravings merge into one line',
        path=WRITER,
        old="""        if (! empty($cart)
            && ! ProductCustomisations::lineCarries($store->id, $product->id, $cart->id, $ssCustomisationAnswers)
        ) {
            $cart = null;
        }""",
        new="""        // removed""",
        test_file=TEST,
        filter='test_two_different_engravings_are_two_basket_lines',
    ),
    Mutation(
        name='5. the limb forces a new line every time, so two identical ones stop merging',
        path=WRITER,
        old="""        if (! empty($cart)
            && ! ProductCustomisations::lineCarries($store->id, $product->id, $cart->id, $ssCustomisationAnswers)
        ) {
            $cart = null;
        }""",
        new="""        if (! empty($cart)) {
            $cart = null;
        }""",
        test_file=TEST,
        filter='test_the_same_engraving_twice_is_one_line_of_two',
    ),
    Mutation(
        # WAS `judge($store->id, $request->product_id, ...)` AND THAT MUTATION WAS INVALID, not
        # merely unasserted: in this method `$product` IS `Product::find($request->product_id)`, so
        # the two expressions name the same row by construction and the change is
        # behaviour-preserving. It survived, which is the harness reporting that correctly. The
        # live defect shape on this line is the TENANT, from caller input -- the predicate that is
        # not a predicate, which CLAUDE.md records as having produced four separate defects.
        name='6. the writer takes the tenant from request input instead of from the route',
        path=WRITER,
        old="""        $ssCustomisationErrors = ProductCustomisations::judge($store->id, $product->id, $ssCustomisationAnswers);""",
        new="""        $ssCustomisationErrors = ProductCustomisations::judge($request->store_id, $product->id, $ssCustomisationAnswers);""",
        test_file=TEST,
        filter='test_the_basket_writer_itself_refuses_an_unanswered_required_field',
    ),

    # ---------------------------------------------------------------------------------------------
    # the service: one rule set
    # ---------------------------------------------------------------------------------------------
    Mutation(
        name='7. `judge()` stops reporting a refusal, so only the writer would catch one',
        path=SERVICE,
        old="""        return self::decide($storeId, $productId, $answers)['errors'];""",
        new="""        return [];""",
        test_file=TEST,
        filter='test_a_required_field_left_empty_refuses_the_add_and_names_the_field',
    ),
    Mutation(
        name='8. `lineCarries()` always says yes (the merge hazard, from inside the service)',
        path=SERVICE,
        old="""        if (self::forProduct($storeId, $productId)->isEmpty()) {
            return true;
        }""",
        new="""        return true;""",
        test_file=TEST,
        filter='test_two_different_engravings_are_two_basket_lines',
    ),
    Mutation(
        name='9. `lineCarries()` compares the RAW answers, so `#FF0000` and `#ff0000` are two lines',
        path=SERVICE,
        old="""        foreach (self::decide($storeId, $productId, $answers)['accept'] as $entry) {
            $wanted[(int) $entry['field']->id] = $entry['value'];
        }""",
        new="""        foreach ($answers as $fieldId => $value) {
            $wanted[(int) $fieldId] = (string) $value;
        }""",
        test_file=TEST,
        # NOT the plain-text case: that posts the SAME bytes twice, so a raw comparison answers
        # correctly there and this mutation SURVIVED it. A colour is the shape where cleaning
        # matters, because `cleanValue()` folds the casing.
        filter='test_the_same_colour_in_another_casing_is_one_line',
    ),
    Mutation(
        name='10. a posted key naming no offered field is silently dropped instead of refused',
        path=SERVICE,
        old="""            if ($key === false || ! $offered->has($key)) {
                $errors[(int) $postedId] = self::REASON_NOT_OFFERED;
            }""",
        new="""            if (false) {
                $errors[(int) $postedId] = self::REASON_NOT_OFFERED;
            }""",
        test_file=TEST,
        filter='test_a_posted_field_this_product_does_not_offer_is_refused',
    ),

    # ---------------------------------------------------------------------------------------------
    # the door
    # ---------------------------------------------------------------------------------------------
    Mutation(
        # DECLARED SURVIVOR, AND THE DECLARATION IS THE FINDING. Removing the door's predicate does
        # NOT let another tenant's product into this store's basket, because the WRITER holds the
        # same control (`P01-COMMERCE-SEC-01`, the measured S19 stock drain) and refuses with the
        # same sentence. So the door's predicate is defence in depth rather than the control, and
        # the control is covered by the security suites that drive the writer directly. Declaring
        # it keeps BOTH directions honest: if the writer's control were ever removed, this mutation
        # starts being CAUGHT and the harness fails on that, which is how a declared survivor
        # reports a control moving instead of hiding it.
        name="11. the door's product lookup loses its store predicate",
        path=DOOR,
        old="""            : Product::where('id', $key)->where('store_id', $store->id)->first();""",
        new="""            : Product::where('id', $key)->first();""",
        test_file=TEST,
        filter='test_the_product_must_belong_to_the_store_in_the_url',
        expected='survives',
    ),
    Mutation(
        name='12. the door forwards the posted `product_id` instead of the route segment',
        path=DOOR,
        old="""        $request->merge(['product_id' => (int) $product->id]);""",
        new="""        // removed""",
        test_file=TEST,
        filter='test_a_body_key_cannot_redirect_the_add_to_another_product',
    ),
    Mutation(
        name='13. a refused form comes back empty',
        path=DOOR,
        old="""        return redirect()->back()->withInput($input);""",
        new="""        return redirect()->back();""",
        test_file=TEST,
        filter='test_a_refused_form_comes_back_filled_in',
    ),
    Mutation(
        name='14. the quantity is not carried back, so three becomes one',
        path=DOOR,
        old="""        if (is_scalar($qty)) {
            $input['qty'] = (string) $qty;
        }""",
        new="""        if (false) {
            $input['qty'] = (string) $qty;
        }""",
        test_file=TEST,
        filter='test_a_refused_form_comes_back_filled_in',
    ),
    Mutation(
        name='15. the door refuses with no per-field message, only a toast',
        path=DOOR,
        old="""        return $this->again($answers, $request)
            ->withErrors($bag)""",
        new="""        return $this->again($answers, $request)
            ->withErrors([])""",
        test_file=TEST,
        filter='test_a_required_field_left_empty_refuses_the_add_and_names_the_field',
    ),

    # ---------------------------------------------------------------------------------------------
    # the variant resolution
    # ---------------------------------------------------------------------------------------------
    Mutation(
        name='16. an unresolved combination falls back to the first variant',
        path=DOOR,
        old="""            if (! $variant || ! VariantCombination::isOffered($variant)) {""",
        new="""            if (false) {""",
        test_file=TEST,
        filter='test_a_combination_the_merchant_does_not_sell_is_refused_by_name',
    ),
    Mutation(
        name='17. the chosen terms are ignored and the page default is bought instead',
        path=DOOR,
        old="""            $request->merge(['variant_id' => (int) $variant->id]);""",
        new="""            // removed""",
        test_file=TEST,
        filter='test_the_chosen_terms_resolve_to_the_variant_the_shopper_picked',
    ),
    Mutation(
        name='18. the comparison goes back to a `LIKE`, so `%` names every variant',
        path=COMBINATION,
        old="""        foreach (self::variantsOf($product) as $row) {
            if (self::normalise((string) $row->variant) === $wanted) {
                return $row;
            }
        }

        return null;""",
        new="""        return ProductVariant::query()
            ->where('product_variants.product_id', (int) $product->id)
            ->whereRaw("REPLACE(variant, ' ', '') LIKE ?", [$wanted])
            ->first();""",
        test_file=TEST,
        filter='test_a_wildcard_cannot_stand_in_for_a_combination',
    ),
    Mutation(
        name='19. the fold goes byte-wise, so a differently-cased term resolves nothing',
        path=COMBINATION,
        old="""        return mb_strtolower(str_replace(' ', '', trim($value)));""",
        new="""        return str_replace(' ', '', trim($value));""",
        test_file=TEST,
        filter='test_the_same_combination_in_another_casing_is_the_same_combination',
    ),
    Mutation(
        # WAS the empty-term guard in `wantedName()`, and that mutation was INVALID rather than
        # unasserted: with it removed, a single empty term still joins to `''`, which `resolve()`'s
        # own `$wanted === ''` arm refuses, and a multi-attribute bag joins to `red-`, which no
        # variant is named. The guard is belt-and-braces over an arm that already answers, so
        # nothing observable changes and it survived. The live shape on this leg is the door
        # deciding to resolve at all.
        name='20. the door resolves a combination the shopper never sent',
        path=DOOR,
        old="""        if ((int) $product->variant_product === 1 && $request->has('varint')) {""",
        new="""        if ((int) $product->variant_product === 1) {""",
        test_file=TEST,
        filter='test_a_variant_product_submitted_with_no_chooser_is_refused_by_the_writer',
    ),

    # ---------------------------------------------------------------------------------------------
    # the sentences
    # ---------------------------------------------------------------------------------------------
    Mutation(
        name='21. the required sentence stops naming the field',
        path=MESSAGES,
        old="""            return $name === ''
                ? __('Please fill in the options this item needs before adding it to your basket.')
                : __('Please fill in ":field" before adding this item to your basket.', ['field' => $name]);""",
        new="""            return __('Please fill in the options this item needs before adding it to your basket.');""",
        test_file=TEST,
        filter='test_a_required_field_left_empty_refuses_the_add_and_names_the_field',
    ),
    Mutation(
        name="22. the too-long sentence drops the merchant's ceiling",
        path=MESSAGES,
        old="""            return __('":field" takes at most :count characters. Please shorten it.', [
                'field' => $name,
                'count' => $ceiling,
            ]);""",
        new="""            return __('One of your answers is too long. Please shorten it.');""",
        test_file=TEST,
        filter='test_an_answer_past_the_merchants_ceiling_is_refused_with_the_ceiling',
    ),
    Mutation(
        name="23. the not-offered sentence discloses the other tenant's label",
        path=MESSAGES,
        old="""        if ($reason === ProductCustomisations::REASON_NOT_OFFERED) {
            return __('One of the options you sent is not offered on this item. Please reload the page and choose again.');
        }""",
        new="""        if ($reason === ProductCustomisations::REASON_NOT_OFFERED) {
            return 'Their engraving is not offered here.';
        }""",
        test_file=TEST,
        filter='test_a_posted_field_this_product_does_not_offer_is_refused',
    ),

    # ---------------------------------------------------------------------------------------------
    # what the page offers
    # ---------------------------------------------------------------------------------------------
    Mutation(
        name='24. the offer loses its store predicate, so another tenant\'s field is rendered',
        path=OFFER,
        old="""        $offered = ProductCustomisations::forProduct($store->id, $product->id);""",
        new="""        $offered = \\App\\Models\\ProductCustomisation::query()
            ->where('product_id', $product->id)
            ->where('status', 1)
            ->get();""",
        test_file=TEST,
        filter='test_another_tenants_field_is_never_rendered_on_this_stores_product',
    ),
    Mutation(
        name='25. a withdrawn field is offered again',
        path=SERVICE,
        old="""            ->where('product_customisations.status', 1)
            ->orderBy('product_customisations.position')""",
        new="""            ->orderBy('product_customisations.position')""",
        test_file=TEST,
        filter='test_a_withdrawn_field_is_not_offered_to_the_shopper',
    ),
    Mutation(
        name='26. a file field is offered as a text box',
        path=OFFER,
        old="""        $fields = $offered->reject(
            fn ($field) => CustomisationFieldType::storesAFile($field->type)
        )->values();""",
        new="""        $fields = $offered->values();""",
        test_file=TEST,
        filter='test_a_file_field_is_not_rendered_and_does_not_block_the_form',
    ),
    Mutation(
        name='27. the plain add-to-cart is offered beside the form again',
        path=DETAIL,
        old="""                            @elseif (!empty($ssPersonalisation) && !empty($ssPersonalisation['fields']))""",
        new="""                            @elseif (false)""",
        test_file=TEST,
        filter='test_the_plain_add_to_cart_button_is_not_offered_beside_the_form',
    ),
    Mutation(
        name='28b. the form is offered for something the checkout will refuse (`INV-004`)',
        path=DETAIL,
        old="""                        @if ($ssAvailability['sellable'])
                            @include('front_end.pages.product-personalisation')
                        @endif""",
        new="""                        @include('front_end.pages.product-personalisation')""",
        test_file=TEST,
        filter='test_an_out_of_stock_product_is_not_offered_a_personalisation_form',
    ),
    Mutation(
        name='28. the form renders for every product, personalisable or not',
        path=FORM,
        old="""@if (!empty($ssPersonalisationOffer) && !empty($ssPersonalisationOffer['fields']))""",
        new="""@if (true)""",
        test_file=TEST,
        filter='test_a_product_with_no_customisation_field_renders_no_form_at_all',
    ),
    Mutation(
        name="29. the variant chooser is left out of the posting form",
        path=FORM,
        old="""                    @if (!empty($ssPersonalisationOffer['variants']))""",
        new="""                    @if (false)""",
        test_file=TEST,
        filter='test_a_variant_product_carries_its_chooser_inside_the_posting_form',
    ),
    Mutation(
        # ANCHORED ON THE TEXT INPUT'S OWN PRECEDING ATTRIBUTE. The same `maxlength` guard is on the
        # textarea seven lines above, so the bare line occurs TWICE and `check()` refused it as a
        # dead anchor -- the harness catching the thing it exists for.
        name="30. the merchant's ceiling never reaches the text control",
        path=FORM,
        old="""                                           value="{{ $ssFieldAnswer }}"
                                           @if ($ssFieldCeiling > 0) maxlength="{{ $ssFieldCeiling }}" @endif""",
        new="""                                           value="{{ $ssFieldAnswer }}"
                                           @if (false) maxlength="{{ $ssFieldCeiling }}" @endif""",
        test_file=TEST,
        filter='test_the_form_renders_the_merchants_label_help_text_and_ceiling',
    ),
]

if __name__ == '__main__':
    # `sys.exit`: the registered-roster gate reads this status, and a bare `check(...)`
    # threw it away -- a dead anchor printed "proves NOTHING" into a gate that read 0.
    if '--check' in sys.argv:
        sys.exit(check(MUTATIONS))

    sys.exit(run(MUTATIONS, command=['vendor/bin/phpunit']))
