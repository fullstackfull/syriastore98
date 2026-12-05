{{-- PRD-005 — «منتجات مكملة»: what the MERCHANT says goes with this product.

     THE DIFFERENCE FROM THE STRIP ABOVE IT IS THE WHOLE POINT. `packages/workdo/FrequentlyProduct`
     renders "Frequently bought together" from
     `Product::where('category_id', …)->inRandomOrder()->limit($limit)` — same category, random, a
     new answer on every page view. This section renders rows a merchant wrote down, in the order
     they chose. Both can be on the page; they are different claims, and the headings say so.

     NOTHING RENDERS WHEN THE MERCHANT HAS CHOSEN NOTHING. No heading, no empty state, no border —
     a shopper is never told that a shop has no suggestions, and a page with no complements is
     byte-identical to the page before this feature existed. `ComplementaryProductsOnProductPageTest`
     asserts that in both directions.

     `$ssComplementaryProducts` is computed in `HomeController::product_detail()` from the ROUTE'S
     OWN STORE (`getStore($storeSlug)`), never from `getCurrentStore()`: that reads the default
     `web` guard, which is null for a shopper and answers for the WRONG store for a shopper who
     also holds a panel login (`CLAUDE.md` §1). It is `[]` when the feature's table is absent, so
     this include is inert until the migration has run.

     NO PRICE ARITHMETIC HERE. Each card prints the product's own price through the same
     `<x-product-card>` every other storefront grid uses; nothing on this page sums, discounts or
     bundles them, because bundle pricing is `PRICE-003` and the owner's.

     THE UTILITIES ARE THE ONES THE SECTIONS AROUND IT USE (`bg-gray-50`, `text-gray-900`,
     `text-gray-600`), and that is deliberate rather than lazy: `public/css/storefront-appearance.css`
     re-points a FIXED set of utilities at dark-mode tokens, so a utility outside that set stays
     light on a dark page while looking correct in every light-mode check — the exact shape that let
     18 contrast failures survive a stylesheet that had already been fixed. --}}
@if (!empty($ssComplementaryProducts))
    <section class="lg:py-20 py-10 bg-gray-50" data-ss-section="complementary-products">
        <div class="md:container w-full mx-auto px-4">
            <div class="flex flex-col md:flex-row items-center justify-between gap-2 lg:mb-8 mb-4">
                <div>
                    <h2 class="text-2xl lg:text-3xl font-bold text-gray-900">
                        {{ __('Goes well with') }}
                    </h2>
                    <p class="text-gray-600">
                        {{ __('Chosen by this store to go with :name', ['name' => $product->name]) }}
                    </p>
                </div>
            </div>

            {{-- A GRID AND NOT A SWIPER. A carousel hides most of its contents behind a control,
                 and the merchant chose at most a dozen items on purpose; a grid shows what they
                 chose, reflows on a phone, and needs no JavaScript to be usable or reachable by
                 keyboard. --}}
            <ul class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-6 list-none p-0 m-0">
                @foreach ($ssComplementaryProducts as $ssComplement)
                    <li class="h-full">
                        <x-product-card :store="$store" :product="$ssComplement" />
                    </li>
                @endforeach
            </ul>
        </div>
    </section>
@endif
