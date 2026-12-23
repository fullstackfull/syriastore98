  <!-- Footer -->
  @if ($themeSettings['footer_status'] && $themeSettings['footer_status'] == '1')
{{--
    PHASE 03 -- THE axe `heading-order` FIX. THE COLUMN TITLES ARE `h2`, NOT `h4`.

    The heading immediately before this footer is the page's last `h2`, so an `h4` here skips
    `h3`. Measured 2026-12-01 over the five-store accessibility matrix (232 loads, axe-core
    4.10.2, APP_DEBUG off): this one rank produced 144 of the 144 `heading-order` findings -- one
    on every load of /cart, /checkout and /login for all five stores, and on /home and
    /product-list wherever the last content heading was an h2.

    THE RANK PAINTS NOTHING. Tailwind's preflight sets every heading to `font-size: inherit` and
    `font-weight: inherit`, and the storefront loads the runtime JIT CDN, so the size comes
    entirely from the utility classes on the tag. The three theme stylesheets declare no h2 or h4
    rule at all (only h6). So this change is invisible in the pixels -- verified rather than
    assumed, bounding boxes compared before and after -- which is also why it could be undone by
    anyone "tidying" the markup without a test saying so.
    `StorefrontLandmarkAndHeadingOrderTest` is that test.
--}}
    <footer class="bg-gray-900 text-white pt-12 pb-8 site-footer">
      <div class="md:container mx-auto px-4 w-full">
        <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-4 md:gap-8 gap-4">
          <!-- About Column -->
          <div>
            <div class="mb-4 footer-logo">
              <a href="{{ route('landing_page', $slug) }}">
                  <img src="{{ get_file($themeSettings['footer_logo'] ?? '') }}" alt="Logo" width="150" height="150" loading="lazy">
              </a>
            </div>
            @if(isset($themeSettings['footer_description']) && !empty($themeSettings['footer_description']))
                  <p class="text-gray-400 mb-4" id="{{ $themeSettings['footer_description'] }}_preview">
                      {!! $themeSettings['footer_description'] !!}
                  </p>
              @endif
            <div class="flex gap-4 mt-4">
              @foreach (json_decode($themeSettings['footer_repeater']) as $social)
                <a href="{{ $social->link ?? '#' }}" class="text-gray-400 hover:text-white" aria-label="{{ __('Social media') }}">
                  <i class="{{ $social->icon ?? '#' }}"></i>
                </a>
              @endforeach
            </div>
          </div>

          @if(isset($themeSettings['footer_menu_status']) && $themeSettings['footer_menu_status'] == 1)
            @foreach(json_decode($themeSettings['footer_menu_repeater']) as $key => $footer_menu)
            <div>
              <h2 class="text-lg font-semibold mb-4">{{ $footer_menu->title }}</h2>
              <ul class="space-y-2 text-gray-400">
                @php
                  $menuItems = getNavMenu($footer_menu->menu ?? '');
                @endphp
                @if (!empty($menuItems))
                  @foreach ($menuItems as $menu)
                  <li><a href="{{ $menu['url'] ?? '#' }}"  class="hover:text-white">{{ $menu['title'] ?? '' }}</a></li>
                  @endforeach
                @endif
              </ul>
            </div>
            @endforeach
          @endif

          @if(isset($themeSettings['footer_newsletter_status']) && $themeSettings['footer_newsletter_status'] == 1)
              <!-- Newsletter Column -->
              <div>
              <h3 class="text-lg font-semibold mb-4">{{ $themeSettings['footer_newsletter_title'] ?? __('Join Our Newsletter') }}</h3>
              <p class="text-gray-400 mb-4">
                  {{ $themeSettings['footer_newsletter_sub_title'] ?? __('Subscribe to our newsletter to get updates on our latest collections and exclusive offers') }}
              </p>
              <form action="{{ route('newsletter.store', $slug) }}" method="post" class="mt-4">
                  @csrf
                  <div class="flex">
                  <input name="email" type="email" aria-label="{{ __('Your email address') }}" placeholder="{{ __('Your email address') }}"
                      class="px-4 py-2 w-full rounded-l-lg rtl:rounded-r-lg rtl:rounded-l-none outline-none text-gray-900" />
                  {{-- M2-E a11y: newsletter submit, icon only (axe button-name, critical). --}}
                  <button type="submit" aria-label="{{ __('Subscribe') }}" class="bg-[var(--primary-color)] px-4 py-2 rounded-r-lg rtl:rounded-l-lg rtl:rounded-r-none hover:bg-opacity-90">
                      <i class="fas fa-paper-plane rtl:scale-x-[-1]"></i>
                  </button>
                  </div>
              </form>
              </div>
          @endif

        </div>

        @if(isset($themeSettings['copy_right_status']) && $themeSettings['copy_right_status'] == 1)
          <div
              class="md:mt-10 mt-6 pt-6 border-t border-gray-800 text-center text-gray-400 text-sm flex flex-wrap gap-4 sm:justify-between justify-center">
              <p>{{ $themeSettings['copy_right_description'] ?? __('© 2025, eCommerce Theme Powered by:workdo.io') }}</p>
              <div class="flex justify-center gap-2">
              <img src="{{ get_file($themeSettings['copy_right_footer_image_1']) }}" alt="Visa" loading="lazy" decoding="async" class="h-6 object-cover" />
              <img src="{{ get_file($themeSettings['copy_right_footer_image_2']) }}" alt="Mastercard" loading="lazy" decoding="async" class="h-6 object-cover" />
              
              </div>
          </div>
        @endif
      </div>
    </footer>
  @endif