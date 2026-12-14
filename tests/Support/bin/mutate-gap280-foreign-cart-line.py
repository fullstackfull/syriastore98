#!/usr/bin/env python3
"""
MUTATIONS FOR GAP-280 — A FOREIGN PRODUCT IN A PRICED BASKET.

The defect: both cart readers folded another store's price into this store's total
(`total_final_price = 87.00` measured on a basket whose honest total is 10.00), on a basket the
checkout then refused — so the shopper was shown a figure they could never pay, with no line named
and nothing to remove. `Product::ProductPrice()` was a SECOND site, because it re-finds the product
itself, so a predicate at the seventeen callers would not have closed the eighteenth.

THE DECISION ENACTED: exclude the line from the total, report it to the shopper as removable, and
leave the total payable. `ForeignCartLineIsNotPricedTest` (18 cases) and the replaced contract case
in `ForeignProductCartReadFeedsTheGateTest` are what these mutations are driven against.

WHAT EACH GROUP PROVES:

  1-3   THE REVERT, one per site: the signed-in reader, the guest reader, the price engine. These
        are the project's stricter-than-TDD rule made repeatable — put the defect back and the test
        must say so.
  4-5   THE RULE ITSELF, in BOTH directions. Tightened to equality a legacy NULL `store_id` product
        becomes foreign and a working storefront starts losing lines; answered always-false the
        whole fix is inert. A predicate guarded in one direction only is how this repository's
        censuses have repeatedly passed for the wrong reason.
  6-7   THE REASON, one per arm. Collapsing `not_sold_by_this_store` into `product_unavailable`
        leaves the shopper told something FALSE about a product that exists — the GAP-303 class of
        defect, which the register calls worse than the one it was found under.
  8-9   THE SENTENCE, in English and in Arabic. The storefront is bilingual and `__()` around an
        UNDECLARED key also returns English, so a source grep cannot tell a translated string from
        an untranslated one: the Arabic mutation deletes the ar.json entry and the notice test must
        notice.
  10    THE DISCLOSURE GATE GAP-241 INSTALLED, which this change must not quietly undo: relax it
        and store B's product name reaches a store-A payload.
  11    THE CHECKOUT GATE, which is now PRE-EMPTED rather than removed. Seven checkout writers still
        depend on it for a basket array assembled some other way, so disarming it must be caught —
        and the replaced contract case is what catches it.
  12    THE VARIANT ARM of the engine, because it takes a different base (`product_variants.price`)
        and a guard in one arm only is the per-branch mistake `GuardsGatewayReturn`'s own docblock
        records.
  14-17 THE GATE REPAIR THE READERS MADE NECESSARY, which is the part of this slice a reviewer is
        least likely to re-derive. Excluding a foreign line empties the priced basket when EVERY
        line is foreign, so the checkout gate -- whose input IS the readers' output -- had nothing
        left to object to: the refusal degraded to the false "Cart is empty." and, on the gateway
        arm, `new Order()` sits OUTSIDE the `if (!empty($products))` that wraps only the stock loop,
        so an empty priced basket would have written an order with no lines against a captured
        payment. 14 removes the table consultation that closes it.

        **14 IS FILTERED ON THE DIRECT DRIVE, AND THE REASON IS A FINDING RATHER THAN A WORKAROUND.**
        It was first filtered on `place_order`'s own refusal and SURVIVED -- measured, not assumed.
        The repair ended up with TWO independent mechanisms: every empty-basket branch now asks
        `emptyBasketForeignRefusal()` directly (18), and the gate itself consults the rows when it is
        handed nothing (14). At every checkout surface a shopper can actually reach, the per-site
        question answers FIRST, so removing the gate's own consultation is invisible to a test that
        drives a route. That makes 14's subject defence in depth -- it still carries
        `NMIPayController` and `AuthorizeNetPaymnetController`, whose gates read the SESSION basket
        and are reached before any empty-basket branch -- and it is pinned by driving
        `foreignBasketLines([], $store)` itself. A mutation whose filter is satisfied by a sibling
        control proves nothing about its own subject, which is this repository's standing lesson
        arriving inside a mutation roster. 15 removes its BOUND, consulting
        the table even for a basket that HAS a priced line, which refuses a mixed basket and
        reverses the decision's "the total must then be payable". 16 puts the other store's product
        name into the refusal, which is GAP-241's gate on the new path. 17 drops the ownership test
        so every one of the shopper's own rows is reported, which would refuse ordinary checkouts.
  18-21 THE REST OF THE REPAIR THE READERS MADE NECESSARY, each found by READING a writer rather
        than by a red test, which is why each is pinned. 18: the refusal that replaces the false
        "Cart is empty." on `place_order`. 19: the same question on a GATEWAY return, asked
        through the shared `foreignCartRowsOf()` that all sixteen empty-basket branches call.
        20: the remove control in the shopper's notice -- the ruling says the line is reported
        "as an unavailable line THEY CAN REMOVE", and with the line excluded from `product_list`
        the cart table renders no row for it, so without this control the shopper is told
        something and handed nothing. 21: the GUEST web writer's blanket
        `Cart::forGuestCookie($cart)->delete()`, harmless only while a mixed basket was refused
        before it.
  13    THE TENANT SOURCE. Replacing the route-resolved store with `getCurrentStore()` is this
        codebase's single most productive defect shape — it reads the DEFAULT (`web`) guard, so it
        is null for a shopper and answers for the MERCHANT when one is signed in. The predicate then
        compares against null, `provablyForeign()` answers false, and every foreign line is priced
        again. Nothing about the code's SHAPE would look wrong.

Run from the repository root:
  python3 tests/Support/bin/mutate-gap280-foreign-cart-line.py
  python3 tests/Support/bin/mutate-gap280-foreign-cart-line.py --check
"""

import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, main  # noqa: E402

API = 'app/Http/Controllers/Api/ApiController.php'
CART = 'app/Models/Cart.php'
PRODUCT = 'app/Models/Product.php'
PREDICATE = 'app/Support/Commerce/CartLineProduct.php'
MESSAGES = 'app/Support/Commerce/UnavailableCartLines.php'
GATE = 'app/Http/Controllers/Concerns/GuardsGatewayReturn.php'
AR = 'resources/lang/ar.json'

TEST = 'tests/Feature/Security/ForeignCartLineIsNotPricedTest.php'
GATE_TEST = 'tests/Feature/Security/ForeignProductCartReadFeedsTheGateTest.php'
NOTICE_TEST = 'tests/Feature/Storefront/CartStaleLineNoticeRendersTest.php'

SIGNED_IN = 'test_the_signed_in_total_excludes_another_stores_line'
GUEST = 'test_the_guest_total_excludes_another_stores_line'
ENGINE = 'test_product_price_refuses_to_price_another_stores_product'
ENGINE_VARIANT = 'test_product_price_refuses_a_foreign_variant_line'
ENGINE_CONTROL = 'test_product_price_still_prices_this_stores_own_and_legacy_products'
NULL_STORE = 'test_a_null_store_id_product_is_still_priced'
REPORTED = 'test_the_foreign_line_is_reported_as_unavailable_with_its_own_reason'
NO_NAME = 'test_the_excluded_line_does_not_carry_the_other_stores_name_or_image'
CONTRACT = 'test_the_cart_read_excludes_a_foreign_line_and_the_gate_still_refuses_one'
NOTICE_AR = 'test_the_not_sold_here_notice_renders_in_arabic'
ALL_FOREIGN = 'test_place_order_still_refuses_a_basket_of_nothing_but_foreign_lines'
GATE_ROWS = 'test_the_gate_asks_the_cart_rows_when_nothing_is_priced_and_only_then'
GATE_OWN = 'test_the_gate_does_not_object_to_an_own_cart_row'
GUEST_DELETE = 'test_a_guests_unavailable_line_survives_the_web_cod_order'

SERVICE = 'app/Services/PaymentService.php'
NOTICE = 'resources/views/front_end/partials/cart-unavailable-notice.blade.php'
CHAIN_TEST = 'tests/Feature/Security/ForeignProductCartChainTest.php'
CHAIN_GATEWAY = 'test_a_gateway_return_refuses_a_foreign_product_before_its_stock_loop'
NOTICE_REMOVE = 'test_the_notice_offers_a_remove_control_carrying_the_real_cart_id'

MUTATIONS = [
    # ─────────────────────────────────────────────────── 1-3. the revert, one per site
    Mutation(
        name='REVERT (1/3): the signed-in reader prices a foreign line again',
        path=API,
        old='            if ($ssLineIsForeign || empty($ssLineProduct) || ($ssLineVariantId > 0 && empty($ssLineVariant))) {',
        new='            if (empty($ssLineProduct) || ($ssLineVariantId > 0 && empty($ssLineVariant))) {',
        test_file=TEST,
        filter=SIGNED_IN,
    ),
    Mutation(
        name='REVERT (2/3): the guest reader prices a foreign line again',
        path=CART,
        old='                if ($ssLineIsForeign || empty($ssLineProduct) || ($ssLineVariantId > 0 && empty($ssLineVariant))) {',
        new='                if (empty($ssLineProduct) || ($ssLineVariantId > 0 && empty($ssLineVariant))) {',
        test_file=TEST,
        filter=GUEST,
    ),
    Mutation(
        name='REVERT (3/3): ProductPrice() prices another store\'s product again (the SECOND site)',
        path=PRODUCT,
        old="            && \\App\\Support\\Commerce\\CartLineProduct::provablyForeign($product->store_id, $store->id ?? null)) {",
        new="            && false) {",
        test_file=TEST,
        filter=ENGINE,
    ),

    # ───────────────────────────────────────────── 4-5. the rule, in BOTH directions
    Mutation(
        name='the rule is TIGHTENED to equality, so a legacy NULL store_id product becomes foreign',
        path=PREDICATE,
        old="        if ($productStoreId === null || empty($basketStoreId)) {\n            return false;\n        }",
        new="        if (empty($basketStoreId)) {\n            return false;\n        }",
        test_file=TEST,
        filter=NULL_STORE,
    ),
    Mutation(
        name='the rule is LOOSENED to always-false, so the whole fix is inert',
        path=PREDICATE,
        old="        return (int) $productStoreId !== (int) $basketStoreId;",
        new="        return false;",
        test_file=TEST,
        filter=SIGNED_IN,
    ),

    # ──────────────────────────────────── 6-7. the reason, one per arm (the GAP-303 class)
    Mutation(
        name="the signed-in arm reports a foreign line as 'product_unavailable' (tells the shopper something false)",
        path=API,
        old="                    'reason' => $ssLineIsForeign\n                        ? 'not_sold_by_this_store'",
        new="                    'reason' => false\n                        ? 'not_sold_by_this_store'",
        test_file=TEST,
        filter=REPORTED,
    ),
    Mutation(
        name="the guest arm reports a foreign line under the DELETED vocabulary",
        path=CART,
        old="                        'reason' => $ssLineIsForeign\n                            ? 'not_sold_by_this_store'",
        new="                        'reason' => false\n                            ? 'not_sold_by_this_store'",
        test_file=TEST,
        filter=GUEST,
    ),

    # ───────────────────────────────────────── 8-9. the sentence, English and Arabic
    Mutation(
        name='the shopper is given no sentence for a foreign line, so the notice panel never renders',
        path=MESSAGES,
        old="        if ($foreign !== []) {",
        new="        if (false) {",
        test_file=TEST,
        filter=REPORTED,
    ),
    Mutation(
        name='the Arabic translation of the new sentence is deleted, so an Arabic shopper reads English',
        path=AR,
        old='    "Some items in your cart are not sold by this store, so they are not included in your total. Remove them to continue.": "بعض العناصر في سلتك لا يبيعها هذا المتجر، لذلك لم تُحتسب ضمن الإجمالي. أزِلها للمتابعة.",',
        new='    "Some items in your cart are not sold by this store, so they are not included in your total. Remove them to continue deleted by mutation.": "بعض العناصر في سلتك لا يبيعها هذا المتجر، لذلك لم تُحتسب ضمن الإجمالي. أزِلها للمتابعة.",',
        test_file=NOTICE_TEST,
        filter=NOTICE_AR,
    ),

    # ──────────────────────── 10. the disclosure gate GAP-241 installed, which this must not undo
    Mutation(
        name="GAP-241's name gate is relaxed, so store B's product name reaches a store-A payload",
        path=API,
        old="                $ssNameIsOurs = ! empty($ssLineProduct)\n                    && ($ssLineProduct->store_id === null\n                        || (int) $ssLineProduct->store_id === (int) $store->id);",
        new="                $ssNameIsOurs = ! empty($ssLineProduct);",
        test_file=TEST,
        filter=NO_NAME,
    ),

    # ──────────────── 11. the checkout gate is PRE-EMPTED, not removed -- disarming it must red
    Mutation(
        name='the checkout gate stops refusing a basket array that DOES hold a foreign line',
        path=GATE,
        old="            if ((int) $owner !== (int) $store->id) {\n                $offending[] = $describe('not_sold_by_this_store');",
        new="            if (false) {\n                $offending[] = $describe('not_sold_by_this_store');",
        test_file=GATE_TEST,
        filter=CONTRACT,
    ),

    # ─────────────────────────────────────────────── 12. the engine's VARIANT arm specifically
    Mutation(
        name="the engine's refusal is scoped to non-variant lines only (the per-branch mistake)",
        path=PRODUCT,
        old="        if ($product !== null\n            && \\App\\Support\\Commerce\\CartLineProduct::provablyForeign($product->store_id, $store->id ?? null)) {",
        new="        if ($product !== null && (int) $variantId === 0\n            && \\App\\Support\\Commerce\\CartLineProduct::provablyForeign($product->store_id, $store->id ?? null)) {",
        test_file=TEST,
        filter=ENGINE_VARIANT,
    ),

    # ───────────────────── 13. the tenant source: the route, never getCurrentStore()
    Mutation(
        name='the signed-in predicate takes its store from getCurrentStore() instead of the route',
        path=API,
        old="                && \\App\\Support\\Commerce\\CartLineProduct::provablyForeign($ssLineProduct->store_id, $store->id);",
        new="                && \\App\\Support\\Commerce\\CartLineProduct::provablyForeign($ssLineProduct->store_id, getCurrentStore());",
        test_file=TEST,
        filter=SIGNED_IN,
    ),

    # ───────────────── 14. the gate repair itself: the table is not consulted at all
    Mutation(
        name='the gate stops consulting the cart rows for an empty priced basket (defence in depth removed)',
        path=GATE,
        # The guard's text is now shared with foreignCartRowsOf(), so the anchor carries the
        # SIGNATURE above it: an anchor that matches twice is reported as proving nothing, which
        # is how this was caught rather than silently mutating the wrong method.
        old="    protected function foreignBasketLines($products, $store): array\n    {\n        if (empty($store) || empty($store->id)) {",
        new="    protected function foreignBasketLines($products, $store): array\n    {\n        if (empty($products) || empty($store) || empty($store->id)) {",
        test_file=TEST,
        filter=GATE_ROWS,
    ),

    # ───────────────── 15. the BOUND on it: a mixed basket must still complete
    Mutation(
        name='the gate consults the cart rows even when something IS priced (a mixed basket refused again)',
        path=GATE,
        old="        if (empty($products)) {\n            return $this->foreignCartRowsOf($store);\n        }",
        new="        if (true) {\n            return $this->foreignCartRowsOf($store);\n        }",
        test_file=TEST,
        filter=GATE_ROWS,
    ),

    # ───────────────── 16. GAP-241's name gate on the NEW path
    Mutation(
        name="the table-side refusal carries the other store's product name",
        path=GATE,
        old="                'cart_id' => (int) $row->id,\n                'product_id' => (int) $row->product_id,\n                'variant_id' => (int) ($row->variant_id ?? 0),\n                'name' => '',",
        new="                'cart_id' => (int) $row->id,\n                'product_id' => (int) $row->product_id,\n                'variant_id' => (int) ($row->variant_id ?? 0),\n                'name' => (string) \\App\\Models\\Product::withoutGlobalScopes()->whereKey($row->product_id)->value('name'),",
        test_file=TEST,
        filter=GATE_ROWS,
    ),

    # ───────────────── 17. the ownership test on the table side, dropped
    Mutation(
        name="the table-side guard reports every one of the shopper's rows, not only the foreign ones",
        path=GATE,
        old="            if (! \\App\\Support\\Commerce\\CartLineProduct::provablyForeign($owner, $store->id)) {\n                continue;\n            }",
        new="            if (false) {\n                continue;\n            }",
        test_file=TEST,
        filter=GATE_OWN,
    ),
    # ───────────────── 18. the false "Cart is empty." comes back on place_order
    Mutation(
        name='place_order stops asking WHY the basket is empty (the false "Cart is empty." returns)',
        path=API,
        old="                if ($ssWhyEmpty = $this->emptyBasketForeignRefusal($store, 'place_order')) {",
        new="                if (($ssWhyEmpty = $this->emptyBasketForeignRefusal($store, 'place_order')) && false) {",
        test_file=TEST,
        filter=ALL_FOREIGN,
    ),

    # ───────────────── 19. the same question on the GATEWAY arm, through the shared reader
    Mutation(
        name='the table-side reader answers nothing, so all sixteen empty-basket branches go blind',
        path=GATE,
        old="        foreach ($query->get(['id', 'product_id', 'variant_id']) as $row) {",
        new="        return [];\n\n        foreach ($query->get(['id', 'product_id', 'variant_id']) as $row) {",
        test_file=CHAIN_TEST,
        filter=CHAIN_GATEWAY,
    ),

    # ───────────────── 20. the shopper's remove control
    Mutation(
        name='the notice drops the handler class, so its remove button does nothing when clicked',
        path=NOTICE,
        old='class="ss-btn ss-btn--secondary ss-btn--sm remove_item_from_cart"',
        new='class="ss-btn ss-btn--secondary ss-btn--sm"',
        test_file=NOTICE_TEST,
        filter=NOTICE_REMOVE,
    ),

    # ───────────────── 21. the guest blanket cart delete
    Mutation(
        name='the guest web writer empties the whole cookie basket again, taking the unavailable line',
        path=SERVICE,
        old="            if ($ssForeignGuestRows !== []) {\n                $ssGuestCartQuery->whereNotIn('id', $ssForeignGuestRows);\n            }",
        new="            if (false) {\n                $ssGuestCartQuery->whereNotIn('id', $ssForeignGuestRows);\n            }",
        test_file=TEST,
        filter=GUEST_DELETE,
    ),
]

if __name__ == '__main__':
    sys.exit(main(MUTATIONS))
