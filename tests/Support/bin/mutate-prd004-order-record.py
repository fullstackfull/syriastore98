#!/usr/bin/env python3
"""`PRD-004` -- the mutation roster for the order's record of what the shopper chose.

`ProductCustomisations::attachCartToOrder()` shipped with `PRD-003` and had ZERO callers in
`app/`, so a shopper's engraving was written against a basket line that `clearCartLines()` deleted
one statement later, with no foreign key to cascade. This roster covers the slice that closed
that: the additive `customisation` key on both cart readers, the order-line reader, the
post-commit handover at the three basket-emptying sites, the carry through
`Order::order_detail()`'s key rebuild, and the four surfaces that print it.

Also covered is the `INV-006` regression the slice's own journey found: `availability` was never
carried through that same rebuild, so the merchant's backorder badge and the packing slip's
`backorder` flag were dead for every order ever placed.

Each mutation restores a shape that was either the pre-slice behaviour or a plausible
simplification of the new code. A survivor means the corresponding case asserts something weaker
than it reads.
"""
import os
import sys

sys.path.insert(0, os.path.join(os.path.dirname(os.path.abspath(__file__))))

from mutate import Mutation, run, check  # noqa: E402

GUEST_READER = 'app/Models/Cart.php'
SIGNED_IN_READER = 'app/Http/Controllers/Api/ApiController.php'
LINE_WRITER = 'app/Support/Catalogue/CartCustomisationLine.php'
LINE_READER = 'app/Support/Catalogue/CustomisationOrderLine.php'
HANDOVER = 'app/Support/Catalogue/CustomisationCheckoutHandover.php'
SERVICE_CALLER = 'app/Services/PaymentService.php'
REBUILD = 'app/Models/Order.php'
MERCHANT_VIEW = 'resources/views/order/view.blade.php'
SHOPPER_VIEW = 'resources/views/front_end/pages/order-detail.blade.php'
BASKET_PARTIAL = 'resources/views/front_end/partials/cart-line-customisation.blade.php'

JOURNEY = 'tests/Feature/Journeys/PersonalisedPurchaseJourneyTest.php'
READER_TEST = 'tests/Unit/Catalogue/CustomisationOrderLineTest.php'
HANDOVER_TEST = 'tests/Unit/Catalogue/CustomisationCheckoutHandoverTest.php'
LINE_WRITER_TEST = 'tests/Unit/Catalogue/CartCustomisationLineTest.php'

MUTATIONS = [
    # ---------------------------------------------------------------------------------------------
    # the two cart readers: the only writers of the key, and there are two of them
    # ---------------------------------------------------------------------------------------------
    Mutation(
        name='1. the guest cart reader stops writing the key (the pre-slice behaviour)',
        path=GUEST_READER,
        old="""                $cart_array['product_list'][$key]['customisation'] =
                    \\App\\Support\\Catalogue\\CartCustomisationLine::forLine($cart_value);""",
        new="""                $cart_array['product_list'][$key]['customisation'] = [];""",
        test_file=JOURNEY,
        filter='test_a_guest_personalises_an_item_and_the_order_records_what_they_asked_for',
    ),
    Mutation(
        name='2. the signed-in cart reader stops writing the key (half the shoppers untold)',
        path=SIGNED_IN_READER,
        old="""            $cart_array[ 'product_list' ][ $key ][ 'customisation' ] =
                \\App\\Support\\Catalogue\\CartCustomisationLine::forLine( $value );""",
        new="""            $cart_array[ 'product_list' ][ $key ][ 'customisation' ] = [];""",
        test_file=JOURNEY,
        filter='test_a_signed_in_shopper_sees_their_personalisation_in_the_basket_and_on_their_own_order_screen',
    ),
    Mutation(
        name='3. the guest reader keys the snapshot on the loop position rather than the row',
        path=GUEST_READER,
        old="""                    \\App\\Support\\Catalogue\\CartCustomisationLine::forLine($cart_value);""",
        new="""                    \\App\\Support\\Catalogue\\CartCustomisationLine::forLine((object) ['id' => $key, 'store_id' => $store_id]);""",
        test_file=JOURNEY,
        filter='test_a_guest_personalises_an_item_and_the_order_records_what_they_asked_for',
    ),

    # ---------------------------------------------------------------------------------------------
    # the line writer: the tenant comes off the row, and a blank is not an answer
    # ---------------------------------------------------------------------------------------------
    Mutation(
        name='4. the writer takes the tenant from the resolved store instead of the basket row',
        path=LINE_WRITER,
        old="""        $storeId = $cartRow->store_id ?? null;""",
        new="""        $storeId = getCurrentStore();""",
        test_file=LINE_WRITER_TEST,
        filter='test_the_store_comes_off_the_basket_row',
    ),
    Mutation(
        name='5. the writer copies the whole row list, blank answers included',
        path=LINE_WRITER,
        old="""            if ($label === '' || ($value === '' && $path === '')) {
                continue;
            }""",
        new="""            if (false) {
                continue;
            }""",
        test_file=LINE_WRITER_TEST,
        filter='test_a_blank_row_is_not_printed_as_an_answer',
    ),

    # ---------------------------------------------------------------------------------------------
    # the line reader
    # ---------------------------------------------------------------------------------------------
    Mutation(
        name='6. the reader only understands an array line (the basket partials get objects)',
        path=LINE_READER,
        old="""        if (is_object($carrier)) {
            return $carrier->{$key} ?? null;
        }""",
        new="""        if (false) {
            return $carrier->{$key} ?? null;
        }""",
        test_file=READER_TEST,
        filter='test_an_object_line_with_object_entries_is_read',
    ),
    Mutation(
        name='7. a key that round-tripped as a JSON string reads as an absence',
        path=LINE_READER,
        old="""            $decoded = json_decode($raw, true);
            $raw = is_array($decoded) ? $decoded : null;""",
        new="""            $raw = null;""",
        test_file=READER_TEST,
        filter='test_a_key_that_survived_a_round_trip_as_a_json_string_is_read',
    ),
    Mutation(
        name='8. a blank field is printed as an answer with no answer',
        path=LINE_READER,
        old="""            if ($label === '' || ($value === '' && $path === '')) {
                continue;
            }""",
        new="""            if (false) {
                continue;
            }""",
        test_file=READER_TEST,
        filter='test_an_entry_that_is_not_a_label_and_value_pair_is_dropped',
    ),
    Mutation(
        name="9. the shopper's sentence prints the stored file path",
        path=LINE_READER,
        old="""                : $entry['label'] . ': ' . __('a file you uploaded');""",
        new="""                : $entry['label'] . ': ' . $entry['file_path'];""",
        test_file=READER_TEST,
        filter='test_the_sentence_names_an_upload_and_never_prints_its_path',
    ),
    Mutation(
        name="10. the reader translates the merchant's own label",
        path=LINE_READER,
        old="""                ? $entry['label'] . ': ' . $entry['value']""",
        new="""                ? __($entry['label']) . ': ' . $entry['value']""",
        test_file=READER_TEST,
        filter='test_the_merchants_own_wording_is_printed_verbatim',
        # A SURVIVOR BY CONSTRUCTION AND DECLARED AS ONE. `__()` on a key with no translation
        # returns the key, so for an Arabic label with no `ar.json` entry the output is identical.
        # The case that WOULD catch it cannot exist without adding a translation of a merchant's
        # field name, which is the thing the rule forbids. Declared so that the harness reports it
        # if the lookup ever starts transforming its input.
        expected='survives',
    ),

    # ---------------------------------------------------------------------------------------------
    # the handover: position, predicate and tenant
    # ---------------------------------------------------------------------------------------------
    Mutation(
        name='11. the answers are never handed over (the pre-slice behaviour: they orphan)',
        path=SERVICE_CALLER,
        old="""            CustomisationCheckoutHandover::fromCartLines($cartLinesToClear, $order);""",
        new="""            // removed""",
        test_file=JOURNEY,
        filter='test_a_guest_personalises_an_item_and_the_order_records_what_they_asked_for',
    ),
    Mutation(
        name='12. the handover runs AFTER the basket is emptied, so nothing resolves',
        path=SERVICE_CALLER,
        old="""            CustomisationCheckoutHandover::fromCartLines($cartLinesToClear, $order);

""",
        new="""""",
        test_file=HANDOVER_TEST,
        filter='test_the_handover_runs_before_the_delete_at_every_site',
    ),
    Mutation(
        name="13. the handover drops the cookie limb, so a guest's answers never move",
        path=HANDOVER,
        old="""        } elseif (is_string($line['cookie_session_id'] ?? null) && $line['cookie_session_id'] !== '') {
            $query->forGuestCookie($line['cookie_session_id']);""",
        new="""        } elseif (false) {
            $query->forGuestCookie($line['cookie_session_id']);""",
        test_file=JOURNEY,
        filter='test_a_guest_personalises_an_item_and_the_order_records_what_they_asked_for',
    ),
    Mutation(
        name="14. the handover drops the customer limb, so a signed-in shopper's answers never move",
        path=HANDOVER,
        old="""        if (is_numeric($line['customer_id'] ?? null) && (int) $line['customer_id'] > 0) {
            $query->forCustomer((int) $line['customer_id']);""",
        new="""        if (false) {
            $query->forCustomer((int) $line['customer_id']);""",
        test_file=HANDOVER_TEST,
        filter='test_a_signed_in_shoppers_line_is_resolved_by_their_id_and_not_by_a_cookie',
    ),
    Mutation(
        name='15. a tuple naming neither identity matches every guest line in the store',
        path=HANDOVER,
        old="""        } else {
            return [];
        }""",
        new="""        } else {
            $query->where('customer_id', (int) ($line['customer_id'] ?? 0));
        }""",
        test_file=HANDOVER_TEST,
        filter='test_a_tuple_naming_neither_a_customer_nor_a_cookie_resolves_nothing',
    ),
    Mutation(
        name='16. the handover drops the store limb from the row predicate',
        path=HANDOVER,
        old="""            ->where('store_id', $line['store_id'] ?? null);""",
        new="""            ;""",
        test_file=HANDOVER_TEST,
        filter='test_another_stores_answer_is_not_swept_onto_this_order',
        # A SURVIVOR, AND THE MEASUREMENT IS THE POINT: the store limb here is DEFENCE IN DEPTH and
        # the authority is `ProductCustomisations::attachCartToOrder()`, which carries
        # `where('store_id', …)` on the answer rows AND an order-ownership check. With this limb
        # gone, a tuple can resolve a foreign store's cart id, but the answer rows on it carry that
        # store's `store_id` and are filtered out there -- measured, nothing moves either way. The
        # limb stays because this predicate must MIRROR `clearCartLines()`, which is the whole
        # correctness argument for the method; it is not the thing that stops a cross-tenant move.
        expected='survives',
    ),
    Mutation(
        name="17. the handover uses the ORDER's store for every group, not the line's",
        path=HANDOVER,
        old="""                $moved += ProductCustomisations::attachCartToOrder(
                    $storeId,""",
        new="""                $moved += ProductCustomisations::attachCartToOrder(
                    $order->store_id,""",
        test_file=HANDOVER_TEST,
        filter='test_another_stores_answer_is_not_swept_onto_this_order',
        # A SURVIVOR for the same measured reason as #16, and `$cartLinesToClear` carries ONE store
        # per checkout (`'store_id' => $store->id` at the accumulation site), so the grouping and
        # `$order->store_id` name the same number on every path that exists today. Grouping by the
        # tuple is kept because it is the shape that stays correct if a basket ever spans stores,
        # and because `$order->store_id` is NULLABLE.
        expected='survives',
    ),
    Mutation(
        name='18. the handover accepts anything as an order',
        path=HANDOVER,
        old="""            if (! is_object($order) || empty($order->id) || $lines === []) {
                return 0;
            }""",
        new="""            if (false) {
                return 0;
            }""",
        test_file=HANDOVER_TEST,
        filter='test_a_missing_order_never_throws_into_a_committed_checkout',
    ),
    Mutation(
        name='19. the handover throws into a committed checkout instead of logging',
        path=HANDOVER,
        old="""        } catch (\\Throwable $e) {
            Log::error('Could not hand a basket personalisation over to its committed order', [""",
        new="""        } catch (\\RuntimeException $e) {
            Log::error('Could not hand a basket personalisation over to its committed order', [""",
        test_file=HANDOVER_TEST,
        filter='test_a_tuple_the_builder_cannot_bind_is_swallowed_rather_than_thrown',
    ),

    # ---------------------------------------------------------------------------------------------
    # the key rebuild in `Order::order_detail()` -- the trap that made the bundle key dead too
    # ---------------------------------------------------------------------------------------------
    Mutation(
        name='20. the rebuild drops both carried keys again (the merchant screens go silent)',
        path=REBUILD,
        old="""                        if (isset($product[$ssCarriedLineKey])) {
                            $products[$key][$ssCarriedLineKey] = $product[$ssCarriedLineKey];
                        }""",
        new="""                        if (false) {
                            $products[$key][$ssCarriedLineKey] = $product[$ssCarriedLineKey];
                        }""",
        test_file=JOURNEY,
        filter='test_a_guest_personalises_an_item_and_the_order_records_what_they_asked_for',
    ),
    Mutation(
        name="21. the rebuild stops carrying `availability` (INV-006's badge dies again)",
        path=REBUILD,
        old="""                        \\App\\Support\\Catalogue\\CustomisationOrderLine::KEY,
                        'availability',""",
        new="""                        \\App\\Support\\Catalogue\\CustomisationOrderLine::KEY,""",
        test_file=JOURNEY,
        filter='test_a_backordered_line_is_marked_on_the_merchants_order_screen',
    ),
    Mutation(
        name='22. the rebuild adds the keys unconditionally, changing every line of every order',
        path=REBUILD,
        old="""                        if (isset($product[$ssCarriedLineKey])) {
                            $products[$key][$ssCarriedLineKey] = $product[$ssCarriedLineKey];
                        }""",
        new="""                        $products[$key][$ssCarriedLineKey] = $product[$ssCarriedLineKey] ?? null;""",
        test_file=JOURNEY,
        filter='test_an_unpersonalised_purchase_is_unchanged_and_unmarked',
        # A SURVIVOR, DECLARED. The journey's control case asserts the SHOPPER-facing absence (no
        # marker, no answer row, `[]` from the reader), and a null-valued key satisfies all three:
        # `CustomisationOrderLine::on(null)` is `[]` and `lineWasBackorder(null)` is false. What
        # the unconditional form really changes is the Flutter admin app's `order-detail` payload,
        # which gains two keys on every line of every historical order -- a CONTRACT change this
        # repository asserts in `--testsuite=Contract`, not in a journey. Declared here so the
        # roster records that the guard's reason lives outside this file rather than nowhere.
        expected='survives',
    ),

    # ---------------------------------------------------------------------------------------------
    # the four surfaces
    # ---------------------------------------------------------------------------------------------
    Mutation(
        name="23. the merchant's order screen stops printing the pairs",
        path=MERCHANT_VIEW,
        old="""                                    @if ($ssLineCustomisations !== [])""",
        new="""                                    @if (false)""",
        test_file=JOURNEY,
        filter='test_a_guest_personalises_an_item_and_the_order_records_what_they_asked_for',
    ),
    Mutation(
        name="24. the merchant's order screen prints the label and not the answer",
        path=MERCHANT_VIEW,
        old="""                                                <span class="text-sm">{{ $ssAnswer['value'] !== '' ? $ssAnswer['value'] : __('an uploaded file') }}</span>""",
        new="""                                                <span class="text-sm"></span>""",
        test_file=JOURNEY,
        filter='test_a_guest_personalises_an_item_and_the_order_records_what_they_asked_for',
    ),
    Mutation(
        name="25. the shopper's own order screen stops confirming what they asked for",
        path=SHOPPER_VIEW,
        old="""                        @if ($ssLineCustomisation !== '')""",
        new="""                        @if (false)""",
        test_file=JOURNEY,
        filter='test_a_signed_in_shopper_sees_their_personalisation_in_the_basket_and_on_their_own_order_screen',
    ),
    Mutation(
        name='26. the basket surfaces stop saying what was asked for',
        path=BASKET_PARTIAL,
        old="""@if ($ssLineCustomisation !== '')""",
        new="""@if (false)""",
        test_file=JOURNEY,
        filter='test_a_guest_personalises_an_item_and_the_order_records_what_they_asked_for',
    ),
    Mutation(
        name='27. the basket note loses its live region, so an AJAX re-render is never announced',
        path=BASKET_PARTIAL,
        old="""role="status" aria-live="polite" data-ss-cart-customisation="1\"""",
        new="""data-ss-cart-customisation="1\"""",
        test_file=JOURNEY,
        filter='test_the_basket_note_is_announced_when_the_basket_is_re_rendered',
    ),
]

if __name__ == '__main__':
    # `sys.exit`: the registered-roster gate reads this status, and a bare `check(...)`
    # threw it away -- a dead anchor printed "proves NOTHING" into a gate that read 0.
    if '--check' in sys.argv:
        sys.exit(check(MUTATIONS))

    sys.exit(run(MUTATIONS, command=['vendor/bin/phpunit']))
