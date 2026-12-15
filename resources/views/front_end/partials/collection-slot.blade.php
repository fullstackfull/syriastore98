{{--
    `PRD-006` — A MERCHANT'S COLLECTION, RENDERED IN THE SLOT THEY PLACED IT IN.
    =========================================================================================

        PRD-006  مجموعات منتجات يدوية وذكية وربطها بالثيمات.
                 Manual and smart product collections, linked to themes

    «وربطها بالثيمات» — *linked to the themes* — is the half that had no storefront at all.
    `product_collection_placements`, `CollectionSlot`'s four slots, the merchant screen and
    `ProductCollectionResolver::slotContent()` all shipped on 2026-12-05 and were tested; **no
    template anywhere rendered a placement**, measured by grep. A merchant could build a smart
    collection, place it on the home page, and nothing appeared. This partial is the renderer, and
    it is ONE copy used by all five sites for the reason the basket partials beside it give: the
    same shopper reaches all of them and two copies drift.

    ---------------------------------------------------------------------------------------------
    WHAT THE INCLUDING TEMPLATE PASSES, AND WHAT IT MUST NOT

      @include('front_end.partials.collection-slot', ['ssSlot' => \App\Support\Catalogue\CollectionSlot::HOME_FEATURED])

    `ssSlot` is a CONSTANT written in the template — one of `CollectionSlot`'s four tokens, which
    the resolver normalises and refuses anything else. Never a request value: a slot read from the
    query string would let a visitor render the shop sidebar's placements into the product page,
    and `CollectionSlot::normalise()` is a vocabulary check rather than an authorization one.

    `ssSlotLayout` is `row` (a product-card grid, the three page bodies) or `list` (a narrow
    vertical list, the shop sidebar). Presentation only.

    `ssSlotLimit` caps the products per placement. Defaults to 8, which is what
    `slotContent()`'s own signature defaults to.

    THE STORE IS NOT PASSED. It is `$store`, the row `ViewServiceProvider`'s composer resolved from
    the URL's slug and shares with `main_file` and `front_end.pages.*`; a partial included from one
    of those inherits it. `getCurrentStore()` is not used and must not be: it reads the `web`
    guard, which is null for a shopper and answers for the WRONG store for a shopper who also holds
    a merchant login.

    ---------------------------------------------------------------------------------------------
    THE THEME IS NOT PASSED EITHER, AND THAT IS THE ONE DECISION WORTH READING

    A placement is keyed on `theme_id`, and for a store with no theme chosen the theme that renders
    is NOT `stores.theme_id`: that column is NOT NULL, such a store carries the empty STRING, and
    the composer renders it from `config('theme.active')` — which is also the slug the merchant's
    own placement form always offers. So a view passing `$store->theme_id` would find no placements
    for exactly those stores, silently. `ProductCollectionResolver::slotContentFor()` owns that one
    rule and every include site calls it with no theme at all.

    ---------------------------------------------------------------------------------------------
    ABSENT-SAFE IN FOUR DIRECTIONS, so this renders NOTHING AT ALL unless a merchant placed
    something: the tables absent (`available()` asks the live schema), no placement in this slot,
    a placement whose collection row is gone or disabled, and a collection that currently selects
    no products. An empty heading with no products under it is worse than no section, because it
    reads as a shop with nothing in it.

    ---------------------------------------------------------------------------------------------
    DESIGN-SYSTEM AND MAPPED-UTILITY CLASSES ONLY, which is the measured trap the storefront
    partials beside this record at length: the storefront loads the Tailwind RUNTIME JIT CDN, so a
    utility is injected after the theme stylesheet and wins on source order, and dark mode is
    delivered by `public/css/storefront-appearance.css` re-pointing a FIXED set of utilities at
    tokens. `text-gray-600`, `bg-white` and the type scale are in that set; an indigo or amber
    colour utility would stay light on a dark page while reading perfectly in every light-mode
    check.

    THE HEADING LEVEL IS `h2`, not `h3`: these sections sit as siblings of the page body's own
    `h2` headings on all three pages, and the shop sidebar's `h2` ("Filters") is its sibling too.
    The merchant's own heading text is printed as they typed it and never passed through `__()`,
    which for an Arabic store would hand their wording to an English lookup and print the key.

    `<x-product-card>` IS THE EXISTING CARD and not a second one. It is what `main_file` and the
    catalogue grid already render, so a collection row looks like the shop rather than like a
    bolted-on panel, and the card's own availability, price and wishlist behaviour comes along
    rather than being re-implemented here.
--}}
@php
    $ssSlotRows = \App\Services\ProductCollectionResolver::slotContentFor(
        $store ?? null,
        (string) ($ssSlot ?? ''),
        (int) ($ssSlotLimit ?? 8)
    );
    $ssSlotLayout = ($ssSlotLayout ?? 'row') === 'list' ? 'list' : 'row';
@endphp

@foreach ($ssSlotRows as $ssSlotRow)
    @continue ($ssSlotRow['products']->isEmpty() || trim($ssSlotRow['heading']) === '')

    @if ($ssSlotLayout === 'list')
        <div class="mt-6 pt-5 border-t" data-ss-collection-slot="{{ $ssSlot }}"
             data-ss-collection="{{ $ssSlotRow['placement']->collection_id }}">
            <h2 class="font-bold text-lg md:text-xl mb-4">{{ $ssSlotRow['heading'] }}</h2>
            <ul class="ss-stack">
                @foreach ($ssSlotRow['products'] as $ssSlotProduct)
                    <li>
                        <a class="text-sm text-gray-600 hover:text-primary transition-all duration-300"
                           href="{{ url($store->slug . '/product/' . getProductSlug($ssSlotProduct->id)) }}">{{ $ssSlotProduct->name }}</a>
                    </li>
                @endforeach
            </ul>
        </div>
    @else
        <section class="py-10 lg:py-16" data-ss-collection-slot="{{ $ssSlot }}"
                 data-ss-collection="{{ $ssSlotRow['placement']->collection_id }}">
            <div class="md:container w-full mx-auto px-4">
                <h2 class="font-bold text-2xl md:text-3xl lg:mb-8 mb-4">{{ $ssSlotRow['heading'] }}</h2>
                <div class="grid grid-cols-2 md:grid-cols-3 lg:grid-cols-4 gap-4 lg:gap-6">
                    @foreach ($ssSlotRow['products'] as $ssSlotProduct)
                        <x-product-card :store="$store" :product="$ssSlotProduct" />
                    @endforeach
                </div>
            </div>
        </section>
    @endif
@endforeach
