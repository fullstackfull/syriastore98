{{--
    CUST-005 — THE SHOPPER'S REVIEW LIST.

    Rendered into the product page's tab strip from `front_end/theme_common_table.blade.php`.
    `$reviews` and `$review_count` come from `HomeController::product_detail()` by way of
    `App\Support\Commerce\ProductReviews`, whose docblock carries the store predicate, the
    moderation rule and the reason the author is never resolved through `Testimonial::UserData()`.

    ONE COPY, AND THAT IS ASSERTED. CLAUDE.md records four copies of
    `front_end/layouts/app.blade.php` — one per theme plus this fallback — and the theme's own
    winning via `Theme::set()` then `prependLocation()`. Neither the product-detail view nor the
    tab table is in that class: no theme ships a copy, so this single file is the whole surface.
    `StorefrontProductReviewsRenderTest` pins that premise in both directions, so the day a theme
    does ship one, a test says so instead of the review list silently vanishing for that theme's
    stores.

    EVERY STORED STRING GOES THROUGH BLADE'S ESCAPING ECHO. The title, the prose and the author are
    reviewer-supplied and this is a public page; there is no sanitiser between the column and the
    browser, so Blade's RAW echo form must never appear in this file. The skill's §5.4 is the
    account: a sanitiser is an OUTPUT filter and stored text stays raw, so every sink does its own
    work.

    THAT SENTENCE IS WORDED WITHOUT THE RAW DELIMITERS ON PURPOSE, and the first draft was not.
    `UnescapedOutputCensusTest` is a text census over Blade sources, so prose quoting the construct
    is indistinguishable from the construct: the literal in this very paragraph registered as a
    raw-print site in the file whose whole point is that it has none. CLAUDE.md §3 records the same
    thing happening eight times in three syntaxes, and its instruction is to reword the comment
    rather than add the file to a census's exception list — those lists are security assertions.

    COLOUR. The verified marker reuses the exact pair `P03-A-03` measured for this page's stock
    status: `green-700` (#15803d) is 5.02:1 on white, and the dark value cannot be a utility —
    a darker green on rgb(38,43,51) is worse, not better — so `green-400` (#4ade80, 8.17:1) is set
    in `public/css/storefront-appearance.css`, scoped to this component. Everything else here uses
    only the gray utilities that layer already remaps for dark mode. No brand colour is used for
    text: a theme declares its primary twice (CSS custom property and Tailwind's JS config) and the
    JS value is the one that paints, which is how greentic shipped 18 contrast failures against an
    already-corrected stylesheet.

    ACCESSIBILITY. The stars are decorative icons carrying `aria-hidden`; the rating itself is on
    the group as a real accessible name, so a screen-reader user is not asked to count icons and
    the rating is not conveyed by colour alone.
--}}

<div class="queary-div">
    <div class="flex flex-wrap items-center justify-between gap-4 mb-6">
        <h4 class="font-bold text-xl">{{ __('Reviews') }}</h4>
        @if ($review_count > 0)
            <span class="text-sm text-gray-600">{{ $review_count }}</span>
        @endif
    </div>

    {{-- CUST-005 — THE NO-SCRIPT REVIEW FORM. Measured: the review LIST already rendered
         server-side, but the only writer sits behind `custom.auth` at `{slug}/add-review`, so a
         shopper with scripting off could read reviews and never add one. A signed-in shopper is
         offered a real form; a signed-out one gets a LINK to this store's own customer login,
         because `add_review()` refuses a request with no shopper and a control that looks live and
         answers 401 is worse than a way in — the same decision `favourite-toggle` records.

         The form posts to `product.review.submit`, which forwards to the one review writer. Only
         Blade's escaping echo appears here (see this file's header): the shopper's own title and
         prose never reach a raw sink. `category_id` and `status` are the two fields the writer
         accepts but DERIVES/FORCES — sent so its validator passes, not trusted. No physical-
         direction or unmapped colour utility: the link reuses the mapped gray set, the inputs use
         the theme's own `form-*` classes, and spacing is symmetric so RTL needs nothing of its own. --}}
    @php $ssReviewShopper = auth('customers')->user(); @endphp
    <div class="mb-6" data-ss-section="review-submit">
        @if ($ssReviewShopper === null)
            <a href="{{ route('customer.login', $slug) }}"
               class="inline-flex items-center gap-2 border border-gray-200 bg-white text-gray-700 rounded-md px-3 py-2 text-sm font-medium"
               data-ss-review-signin="{{ $product->id }}">
                {{ __('Sign in to review :name', ['name' => $product->name]) }}
            </a>
        @else
            <form method="POST" action="{{ route('product.review.submit', $slug) }}" class="space-y-4">
                @csrf
                <input type="hidden" name="product_id" value="{{ $product->id }}">
                <input type="hidden" name="category_id" value="{{ $product->category_id }}">
                <input type="hidden" name="status" value="1">

                <h5 class="font-semibold">{{ __('Write a review') }}</h5>

                <div>
                    <label class="block mb-2 font-medium text-sm" for="ss-review-rating-{{ $product->id }}">{{ __('Your rating') }}</label>
                    <select class="form-select" id="ss-review-rating-{{ $product->id }}" name="rating_no" required>
                        <option value="">{{ __('Select a rating') }}</option>
                        @for ($ssStar = 5; $ssStar >= 1; $ssStar--)
                            <option value="{{ $ssStar }}">{{ $ssStar }} / 5</option>
                        @endfor
                    </select>
                </div>

                <div>
                    <label class="block mb-2 font-medium text-sm" for="ss-review-title-{{ $product->id }}">{{ __('Review title') }}</label>
                    <input class="form-input" type="text" id="ss-review-title-{{ $product->id }}" name="title" maxlength="255" required>
                </div>

                <div>
                    <label class="block mb-2 font-medium text-sm" for="ss-review-body-{{ $product->id }}">{{ __('Your review') }}</label>
                    <textarea class="form-input" id="ss-review-body-{{ $product->id }}" name="description" rows="3" required></textarea>
                </div>

                <button type="submit" class="btn-primary" data-ss-review-submit="{{ $product->id }}">
                    {{ __('Submit review') }}
                </button>
            </form>
        @endif
    </div>

    @forelse ($reviews as $review)
        <article class="storefront-review border-b last:border-b-0 py-4"
                 data-review-id="{{ $review['id'] }}">
            <div class="flex flex-wrap items-center gap-3 mb-2">
                <div class="flex text-yellow-400" role="img"
                     aria-label="{{ $review['rating'] }} {{ __('out of 5') }}">
                    @for ($star = 1; $star <= 5; $star++)
                        <i class="fas fa-star {{ $star <= $review['rating'] ? 'text-yellow-400' : 'text-gray-300' }}"
                           aria-hidden="true"></i>
                    @endfor
                </div>

                @if ($review['verified'])
                    <span class="storefront-review-verified inline-flex items-center gap-1 text-sm font-semibold text-green-700">
                        <svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24"
                             fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"
                             stroke-linejoin="round" class="h-4 w-4" aria-hidden="true" focusable="false">
                            <path d="M22 11.08V12a10 10 0 1 1-5.93-9.14" />
                            <path d="m9 11 3 3L22 4" />
                        </svg>
                        {{ __('Verified purchase') }}
                    </span>
                @endif
            </div>

            @if ($review['title'] !== '')
                <h5 class="storefront-review-title font-semibold mb-1">{{ $review['title'] }}</h5>
            @endif

            @if ($review['body'] !== '')
                <p class="storefront-review-body text-gray-700 mb-2">{{ $review['body'] }}</p>
            @endif

            <div class="flex flex-wrap items-center gap-2 text-sm text-gray-600">
                {{-- `?? __('Anonymous')`: the support class answers null when no name can be
                     established for the row, which is every merchant-panel testimonial that was
                     saved without one. A blank byline reads as a rendering fault. --}}
                <span class="storefront-review-author font-semibold">{{ $review['author'] ?? __('Anonymous') }}</span>

                @if ($review['date'] !== '')
                    <span aria-hidden="true">&middot;</span>
                    <time class="storefront-review-date" datetime="{{ $review['iso'] }}">{{ $review['date'] }}</time>
                @endif
            </div>
        </article>
    @empty
        <p class="storefront-review-empty text-gray-600">
            {{ __('No reviews yet.') }} {{ __('Be the first to review this product.') }}
        </p>
    @endforelse
</div>
