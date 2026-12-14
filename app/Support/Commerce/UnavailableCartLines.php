<?php

namespace App\Support\Commerce;

/**
 * THE ONE SENTENCE THE SHOPPER IS SHOWN ABOUT LINES THAT WERE EXCLUDED FROM THEIR BASKET.
 * =================================================================================================
 * GAP-241 / GAP-245 built the mechanism; GAP-280 adds the third reason and is why this is a class.
 *
 * WHY IT IS SHARED RATHER THAN SPELLED TWICE. `Api\ApiController::cart_list()` (signed-in) and
 * `Cart::cart_list_cookie()` (guest) each carried a byte-identical copy of this construction.
 * `CartController::cart_list_sidebar()` picks the arm on `auth('customers')->guest()`, so ONE route
 * renders whichever of the two the shopper happens to fall into — which means two copies of this
 * wording is one route answering two different ways for the same basket. That read/write
 * disagreement was *created* by the first GAP-241 fix and is explicitly not repeated; GAP-281
 * records it. Adding a third reason to two copies was the moment to stop.
 *
 * ---------------------------------------------------------------------------------------------
 * THE EXISTING SENTENCE IS PRESERVED BYTE-FOR-BYTE, BOTH FORMS.
 *
 * `Some items are no longer available and have been removed from your cart.` and its `:products`
 * twin are matched as substrings by `CartStaleLineNoticeRendersTest` (five assertions, in both
 * directions), rendered by `front_end/partials/cart-unavailable-notice.blade.php`, declared in
 * `resources/lang/en.json` and `resources/lang/ar.json`, and fixtured by
 * `tests/Support/bin/render-cart-notice-fragments.php`. Nothing about the deleted-row case changes.
 *
 * AND THE NEW REASON GETS ITS OWN SENTENCE, because the existing one would be FALSE for it. A
 * foreign product is not "no longer available" — it exists, it is simply another store's, and the
 * shopper can still see it on that store's page. GAP-303 closed exactly this class of defect at the
 * three checkout refusals ("Product not found ." about a product that exists) and recorded that a
 * refusal which tells the shopper something untrue is worse than the defect it was found under. The
 * wording reuses the checkout's own vocabulary — `not sold by this store` — so the cart screen and
 * the gate speak with one voice rather than two.
 *
 * MIXED BASKETS GET BOTH SENTENCES, not a merged one. A basket can hold a delisted own product AND
 * a foreign one, and collapsing those into a single "some items" sentence would tell the shopper
 * that their own merchant delisted something that is simply somebody else's.
 *
 * NAMES ARE ONLY EVER THE ONES THE CALLER ALREADY RESOLVED. A foreign line's `name` is `''` by the
 * readers' own disclosure gate, so the foreign sentence is always the nameless form in practice;
 * the named form is kept for the deleted-variant case, which CAN be named from its live product row.
 * Nothing here queries anything, so no new disclosure is possible from this class.
 */
class UnavailableCartLines
{
    /** The reason an excluded line carries when its product belongs to another store. GAP-280. */
    public const REASON_FOREIGN = 'not_sold_by_this_store';

    /**
     * @param  array<int, array{name?: string, reason?: string}>  $lines  `unavailable_products`
     */
    public static function message(array $lines): string
    {
        if ($lines === []) {
            return '';
        }

        $foreign = array_values(array_filter(
            $lines,
            static fn ($line) => ($line['reason'] ?? '') === self::REASON_FOREIGN
        ));
        $gone = array_values(array_filter(
            $lines,
            static fn ($line) => ($line['reason'] ?? '') !== self::REASON_FOREIGN
        ));

        $sentences = [];

        if ($gone !== []) {
            $names = self::names($gone);

            $sentences[] = $names === []
                ? __('Some items are no longer available and have been removed from your cart.')
                : __('Some items are no longer available and have been removed from your cart: :products', [
                    'products' => implode(', ', $names),
                ]);
        }

        if ($foreign !== []) {
            $names = self::names($foreign);

            $sentences[] = $names === []
                ? __('Some items in your cart are not sold by this store, so they are not included in your total. Remove them to continue.')
                : __('Some items in your cart are not sold by this store, so they are not included in your total. Remove them to continue: :products', [
                    'products' => implode(', ', $names),
                ]);
        }

        return implode(' ', $sentences);
    }

    /** @param array<int, array{name?: string}> $lines */
    private static function names(array $lines): array
    {
        return array_values(array_filter(
            array_map(static fn ($line) => trim((string) ($line['name'] ?? '')), $lines),
            static fn ($name) => $name !== ''
        ));
    }
}
