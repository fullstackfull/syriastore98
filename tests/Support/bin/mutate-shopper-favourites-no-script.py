#!/usr/bin/env python3
"""
`CUST-005` — PROVE THE NO-SCRIPT FAVOURITES TESTS NOTICE WHEN THE FIX IS TAKEN AWAY.

Nine mutations over the five files this slice touched: the accessor's two corrections, the door's
outcome reading, the product page's control, the favourites page's server-rendered fragment, and
the favourites table's per-row remove form.

THE RUNNER IS `vendor/bin/phpunit`, NOT `php artisan test`. This worktree's per-package `vendor/`
farm is symlinked, so `php artisan test` dies before PHPUnit starts (`Cannot declare class
ComposerAutoloaderInit..., because the name is already in use`). The shared harness takes the
command rather than this file re-implementing its loop, which is the duplicated-instrument hazard
`CLAUDE.md` records; in a healthy worktree drop the override and nothing else changes.

WHAT EACH MUTATION IS FOR, since a roster read as a list of diffs tells you nothing:

 1-2. THE ACCESSOR. (1) restores the `web`-guard fallback verbatim — the defect — and must redden
      the panel-login case; (2) drops the store predicate and must redden the crossed-store case.
      Those two cases are the only reason either correction is observable, so a survivor here means
      the hardening is untested rather than that it is unnecessary.
   3. THE DOOR'S OUTCOME READING. `FavouriteController::toggle()` flashes `success` only when the
      writer said so. Forced to always succeed, a refused request would arrive as a green flash
      with no row — the shape a shopper would read as "saved" and find gone.
   4. THE GUEST'S WAY IN. The sign-in link's destination, replaced by a dead `#`.
 5-6. THE PRODUCT PAGE'S CONTROL. (5) pins the posted action to `add`, so an already-saved product
      can never be unsaved; (6) removes the include, i.e. the whole control.
 7-8. THE FAVOURITES PAGE. (7) empties the view's print, (8) stops the handler handing the
      fragment in. Both reduce the page to the shell it was, from two different files, because the
      next person may edit either.
   9. THE TABLE'S REMOVE FORM, pinned to `add`: the row would stay and a second row would not be
      written either, which a count-only assertion would miss.
"""

import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

import mutate
from mutate import Mutation

TEST = 'tests/Feature/Storefront/ShopperFavouritesWithoutJavascriptTest.php'

MUTATIONS = [
    Mutation(
        name='1. the accessor falls back to the `web` guard again',
        path='app/Models/Product.php',
        old="""        $customerId = auth('customers')->id();

        if (empty($customerId)) {
            return false;
        }""",
        new="""        $customerId = auth('customers')->id();

        if (empty($customerId)) {
            $customerId = auth()->user() ? auth()->user()->id : 0;
        }""",
        test_file=TEST,
        filter='test_a_panel_login_does_not_decide_whether_a_product_is_a_favourite',
    ),
    Mutation(
        name='2. the accessor stops comparing the row store with the product store',
        path='app/Models/Product.php',
        old="""            ->where('customer_id', $customerId)
            ->where('store_id', $this->store_id)
            ->exists();""",
        new="""            ->where('customer_id', $customerId)
            ->exists();""",
        test_file=TEST,
        filter='test_a_favourite_row_naming_another_store_does_not_mark_the_product',
    ),
    Mutation(
        name='3. the door reports success whatever the writer answered',
        path='app/Http/Controllers/FavouriteController.php',
        old="""        return ($body['status'] ?? false) === true""",
        new="""        return true""",
        test_file=TEST,
        filter='test_a_shopper_of_another_store_is_refused_here',
    ),
    Mutation(
        name='4. the signed-out shopper is offered a dead link',
        path='resources/views/front_end/partials/favourite-toggle.blade.php',
        old="""        <a href="{{ route('customer.login', $store->slug) }}\"""",
        new="""        <a href="#\"""",
        test_file=TEST,
        filter='test_a_signed_out_shopper_is_offered_the_login_instead_of_a_dead_control',
    ),
    Mutation(
        name='5. the control can only ever add',
        path='resources/views/front_end/partials/favourite-toggle.blade.php',
        old="""value="{{ $ssFavouriteOn ? 'remove' : 'add' }}\"""",
        new="""value="add\"""",
        test_file=TEST,
        filter='test_a_shopper_saves_sees_and_unsaves_a_favourite_with_no_script',
    ),
    Mutation(
        name='6. the product page carries no favourite control',
        path='resources/views/front_end/pages/product-detail.blade.php',
        old="""@include('front_end.partials.favourite-toggle')""",
        new="""{{-- removed by the mutation harness --}}""",
        test_file=TEST,
        filter='test_the_product_page_offers_a_signed_in_shopper_a_real_form_to_save_the_product',
    ),
    Mutation(
        name='7. the favourites page prints no fragment',
        path='resources/views/front_end/pages/wishlist.blade.php',
        old="""              {!! $ssFavouritesHtml ?? '' !!}""",
        new="""              """,
        test_file=TEST,
        filter='test_a_shopper_saves_sees_and_unsaves_a_favourite_with_no_script',
    ),
    Mutation(
        name='8. the handler hands no fragment to the favourites page',
        path='app/Http/Controllers/HomeController.php',
        old="""        $rendered = app(\\App\\Http\\Controllers\\WishlistController::class)->wishlist($request);""",
        new="""        $rendered = null;""",
        test_file=TEST,
        filter='test_the_favourites_page_does_not_show_another_stores_favourites',
    ),
    Mutation(
        name='9. the favourites table row can only ever add',
        path='resources/views/front_end/common/wish_list.blade.php',
        old="""<input type="hidden" name="wishlist_type" value="remove">""",
        new="""<input type="hidden" name="wishlist_type" value="add">""",
        test_file=TEST,
        # NOT `test_removing_one_favourite_leaves_the_others`: that case posts to the door with a
        # hand-written action and never reads the page, so this mutation SURVIVED it -- measured,
        # and the reason the journey now submits the row's own form instead.
        filter='test_a_shopper_saves_sees_and_unsaves_a_favourite_with_no_script',
    ),
]

if __name__ == '__main__':
    if '--check' in sys.argv:
        sys.exit(mutate.check(MUTATIONS))
    sys.exit(mutate.run(MUTATIONS, command=['vendor/bin/phpunit']))
