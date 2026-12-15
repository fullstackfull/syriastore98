{{--
    `CUST-005` — «المفضلة», THE PART A SHOPPER CAN REACH WITHOUT JAVASCRIPT.
    =============================================================================================

    MEASURED BEFORE IT WAS BUILT, and the measurement is the reason this file exists rather than a
    second heart icon: the shipped storefront's only way to save a favourite is a bare button on a
    product CARD, read by one jQuery handler and posted as JSON. The product DETAIL page — the one
    page every product has, and the page a shopper reaches from search, from a category, from a
    bundle and from the complement rail — carried no favourite control at all. Zero occurrences of
    `wish` in it or in the three hook stacks it renders.

    So this is a real form, posting to `favourite.toggle`, which forwards to
    `WishlistController::product_wishlist()` — the shop's one favourite writer. Every predicate is
    that writer's: the principal merged from the shopper's own session over anything posted, the
    customer-belongs-to-this-store comparison, the explicit `products.store_id` predicate, the
    already-saved branch, the activity log and the badge count. This view invents none of them and
    works with scripting switched off.

    ---------------------------------------------------------------------------------------------
    A SIGNED-OUT SHOPPER IS OFFERED A WAY IN, NOT A CONTROL THAT WILL REFUSE THEM.

    A favourite belongs to a customer: `product_wishlist()` refuses a request with no shopper
    (HTTP 401, in its own sentence) and there is no guest favourites store. The shipped card button
    handles that by sending the browser to the login page from script. With no script that would be
    a button that looks live and answers an error, so a signed-out shopper gets a LINK to the
    store's own customer login instead — same place, no script, and the accessible name says why.
    Decision taken under the Phase 02 working rules and recorded in `CUST-005`'s row.

    ---------------------------------------------------------------------------------------------
    THE NAME OF THE CONTROL NAMES THE PRODUCT.

    "Add to Wishlist" repeated down a page tells a screen-reader user nothing about which product
    they are on. There is one of these per product page, but the wording is the same on the
    favourites page's own rows where there are many, so it is written once, here, in the form the
    plan's own word «المفضلة» translates to: favourites, not "wishlist".

    ---------------------------------------------------------------------------------------------
    COLOURS ARE MAPPED UTILITIES OR DESIGN-SYSTEM CLASSES.

    The storefront loads the Tailwind runtime JIT CDN, so a utility is injected after the theme
    stylesheet and wins on source order, and `public/css/storefront-appearance.css` re-points only
    a FIXED set of them for dark mode — anything outside it stays light on a dark page while
    passing every light-mode check, which is how 18 contrast failures survived a stylesheet that
    had already been fixed. `mt-*` and `py-*`/`px-*` are symmetric spacing, so right-to-left needs
    nothing of its own; no physical-direction utility appears here, which a test asserts.

    No directive name and no comment delimiter is spelled in this comment: the compiler stores raw
    blocks and pushes before it strips comments, and it compiles a directive wherever it appears.
    `CLAUDE.md` §1 records the three forms this project has paid for.
--}}
@php
    $ssFavouriteShopper = auth('customers')->user();
    $ssFavouriteOn = $ssFavouriteShopper !== null && (bool) ($product->in_whishlist ?? false);
@endphp

<div class="mt-3" data-ss-section="favourite-toggle">
    @if ($ssFavouriteShopper === null)
        <a href="{{ route('customer.login', $store->slug) }}"
           class="inline-flex items-center gap-2 border border-gray-200 bg-white text-gray-700 rounded-md px-3 py-2 text-sm font-medium"
           data-ss-favourite-signin="{{ $product->id }}">
            {{ __('Sign in to save :name to your favourites', ['name' => $product->name]) }}
        </a>
    @else
        <form method="POST" action="{{ route('favourite.toggle', $store->slug) }}">
            @csrf
            <input type="hidden" name="product_id" value="{{ $product->id }}">
            <input type="hidden" name="wishlist_type" value="{{ $ssFavouriteOn ? 'remove' : 'add' }}">
            <button type="submit"
                    class="inline-flex items-center gap-2 border border-gray-200 bg-white text-gray-700 rounded-md px-3 py-2 text-sm font-medium"
                    data-ss-favourite="{{ $product->id }}"
                    data-ss-favourite-state="{{ $ssFavouriteOn ? 'on' : 'off' }}">
                {{ $ssFavouriteOn
                    ? __('Remove :name from your favourites', ['name' => $product->name])
                    : __('Save :name to your favourites', ['name' => $product->name]) }}
            </button>
        </form>
    @endif
</div>
