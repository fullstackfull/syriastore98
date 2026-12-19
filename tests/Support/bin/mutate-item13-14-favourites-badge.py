#!/usr/bin/env python3
"""`CUST-005` / ITEMS 13 AND 14 -- the mutation roster for the header favourites badge.

The per-theme entries are the point: each one edits ONE theme's header, and the data-provider case
must then fail -- which it can only do through the dataset for that theme, because each dataset
asserts it rendered its own header by a string unique to that file. A roster over this surface has
already caught a case that was measuring the FIRST theme three times (`Theme::set()` prepends view
locations within a process, so a loop inside one method never leaves it).

FILTERS ARE BARE METHOD NAMES, which is this project's convention and what `check()` validates
against: `--filter 'method.*dataset'` would select the one dataset, but `check()` reads
`function <filter>(` out of the test file and would call every such entry a DEAD FILTER. The run
output names the dataset that failed, so nothing is lost.
"""
import os
import sys

sys.path.insert(0, os.path.join(os.path.dirname(os.path.abspath(__file__))))

from mutate import Mutation, run, check  # noqa: E402

MODEL = 'app/Models/Wishlist.php'
TEST = 'tests/Feature/Storefront/ShopperFavouritesBadgeAcrossThemesTest.php'

def header(theme):
    return 'themes/%s/views/front_end/partison/header.blade.php' % theme

MUTATIONS = [
    Mutation(
        name='1. greentic goes back to the literal 0',
        path=header('greentic'),
        old='wishlist-count">{{ \\App\\Models\\Wishlist::WishCount() }}</span>',
        new='wishlist-count">0</span>',
        test_file=TEST,
        filter='test_the_badge_counts_a_shoppers_favourites_without_script',
    ),
    Mutation(
        name='2. techzonix goes back to the literal 0',
        path=header('techzonix'),
        old='wishlist-count">{{ \\App\\Models\\Wishlist::WishCount() }}</span>',
        new='wishlist-count">0</span>',
        test_file=TEST,
        filter='test_the_badge_counts_a_shoppers_favourites_without_script',
    ),
    Mutation(
        name='3. stylique loses the class the script updates',
        path=header('stylique'),
        old='<span class="cart-badge wishlist-count">',
        new='<span class="cart-badge">',
        test_file=TEST,
        filter='test_every_header_copy_prints_the_count',
    ),
    Mutation(
        name='4. stylique loses the class, and the per-theme case notices too',
        path=header('stylique'),
        old='<span class="cart-badge wishlist-count">',
        new='<span class="cart-badge">',
        test_file=TEST,
        filter='test_the_badge_counts_a_shoppers_favourites_without_script',
    ),
    Mutation(
        name='5. the store limb is removed from the count',
        path=MODEL,
        old="""            $return = Wishlist::where('customer_id', auth('customers')->user()->id)
                ->where('store_id', $storeId)
                ->count();""",
        new="""            $return = Wishlist::where('customer_id', auth('customers')->user()->id)
                ->count();""",
        test_file=TEST,
        filter='test_the_count_takes_the_store_it_is_given',
    ),
    Mutation(
        name='6. the limb is removed, and a RENDERED page notices (greentic)',
        path=MODEL,
        old="""            $return = Wishlist::where('customer_id', auth('customers')->user()->id)
                ->where('store_id', $storeId)
                ->count();""",
        new="""            $return = Wishlist::where('customer_id', auth('customers')->user()->id)
                ->count();""",
        test_file=TEST,
        filter='test_the_badge_counts_this_stores_favourites_only',
    ),
    Mutation(
        name='7. the zero guard is removed (DECLARED SURVIVOR -- measured)',
        path=MODEL,
        old="""            if ($storeId <= 0) {
                return 0;
            }""",
        new="""            if (false) {
                return 0;
            }""",
        test_file=TEST,
        filter='test_the_count_refuses_to_answer_without_a_store',
        # MEASURED SURVIVING, and the measurement is why the guard stays rather than why it goes:
        # the fallback is `(int) (getRouteStoreId() ?? 0)`, so with nothing to resolve `$storeId`
        # is 0 and the query becomes `where('store_id', 0)`, which matches no row -- the count is
        # already 0 without the guard. The guard is therefore NOT load-bearing today. It is kept
        # because it states the refusal explicitly and fails closed if the `?? 0` ever becomes a
        # null: `where('store_id', null)` is `IS NULL`, which WOULD match rows. Keeping a declared
        # survivor here is the honest record; removing the guard to make the roster look better
        # would trade a stated intent for a tidier number.
        expected='survives',
    ),
    Mutation(
        name='8. the store is read from the web guard instead of the route',
        path=MODEL,
        old="$storeId = $storeId !== null ? (int) $storeId : (int) (getRouteStoreId() ?? 0);",
        new="$storeId = $storeId !== null ? (int) $storeId : (int) (getCurrentStore() ?? 0);",
        test_file=TEST,
        filter='test_the_route_supplies_the_store_when_no_argument_is_given',
    ),
    Mutation(
        name='9. the signed-in check is dropped',
        path=MODEL,
        old="        if (auth('customers')->check()) {",
        new="        if (true) {",
        test_file=TEST,
        filter='test_the_count_is_zero_for_a_visitor_who_is_not_signed_in',
    ),
]

if __name__ == '__main__':
    # `sys.exit`: the registered-roster gate reads this status, and a bare `check(...)`
    # threw it away -- a dead anchor printed "proves NOTHING" into a gate that read 0.
    if len(sys.argv) > 1 and sys.argv[1] in ('check', '--check'):
        sys.exit(check(MUTATIONS))

    sys.exit(run(MUTATIONS, command=['vendor/bin/phpunit']))
