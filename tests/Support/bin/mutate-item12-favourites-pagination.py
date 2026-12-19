#!/usr/bin/env python3
"""`CUST-005` / ITEM 12 -- the mutation roster for favourites pagination."""
import os
import sys

sys.path.insert(0, os.path.join(os.path.dirname(os.path.abspath(__file__))))

from mutate import Mutation, run, check  # noqa: E402

WC = 'app/Http/Controllers/WishlistController.php'
FRAGMENT = 'resources/views/front_end/common/wish_list.blade.php'
TEST = 'tests/Feature/Storefront/ShopperFavouritesWithoutJavascriptTest.php'

MUTATIONS = [
    Mutation(
        name='1. the handler goes back to the whole list',
        path=WC,
        old="""                ->orderByDesc('id')
                ->paginate(self::FAVOURITES_PER_PAGE);
            $count = $wishlists->total();""",
        new="""                ->orderByDesc('id')
                ->get();
            $count = $wishlists->count();""",
        test_file=TEST,
        filter='test_the_favourites_page_is_paged',
    ),
    Mutation(
        name='2. the badge count becomes the page size',
        path=WC,
        old="            $count = $wishlists->total();",
        new="            $count = $wishlists->count();",
        test_file=TEST,
        filter='test_the_fragment_endpoint_still_counts_every_favourite',
    ),
    Mutation(
        name='3. the pager is never rendered',
        path=FRAGMENT,
        old="""@if ($wishlists instanceof \\Illuminate\\Contracts\\Pagination\\Paginator && $wishlists->lastPage() > 1)""",
        new="""@if (false)""",
        test_file=TEST,
        filter='test_the_favourites_page_is_paged',
    ),
    Mutation(
        name='4. the pager links are built from the current request',
        path=FRAGMENT,
        old="""            <a href="{{ route('wishlist', [$slug, 'page' => $wishlists->currentPage() + 1]) }}\"""",
        new="""            <a href="{{ request()->fullUrlWithQuery(['page' => $wishlists->currentPage() + 1]) }}\"""",
        test_file=TEST,
        filter='test_the_pager_links_work_from_the_scripted_door_too',
    ),
    Mutation(
        name='5. the ordering is dropped, so the pages are whatever the engine returns',
        path=WC,
        old="                ->orderByDesc('id')\n",
        new="",
        test_file=TEST,
        filter='test_the_second_page_holds_the_remaining_favourites',
    ),
    Mutation(
        name='6. the paged query loses its store predicate',
        path=WC,
        old="""            $wishlists = Wishlist::where('customer_id', auth('customers')->user()->id)
                ->where('store_id', $store->id)""",
        new="""            $wishlists = Wishlist::where('customer_id', auth('customers')->user()->id)""",
        test_file=TEST,
        filter='test_another_stores_favourites_do_not_appear_in_these_pages',
    ),
    Mutation(
        name='7. the pager stops checking it was handed a paginator',
        path=FRAGMENT,
        old="""@if ($wishlists instanceof \\Illuminate\\Contracts\\Pagination\\Paginator && $wishlists->lastPage() > 1)""",
        new="""@if ($wishlists->lastPage() > 1)""",
        test_file=TEST,
        filter='test_a_signed_out_visitor_does_not_break_the_pager',
    ),
]

if __name__ == '__main__':
    # `sys.exit`: the registered-roster gate reads this status, and a bare `check(...)`
    # threw it away -- a dead anchor printed "proves NOTHING" into a gate that read 0.
    if len(sys.argv) > 1 and sys.argv[1] in ('check', '--check'):
        sys.exit(check(MUTATIONS))

    sys.exit(run(MUTATIONS, command=['vendor/bin/phpunit']))
