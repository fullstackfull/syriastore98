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
  <footer class="bg-gray-900 text-white md:pt-16 pt-10 md:pb-8 pb-4">
    <div class="md:container w-full mx-auto px-4">
      <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-4 md:gap-8 gap-5 md:mb-10 mb-6 md:text-base text-sm">
        <div>
          <div class="footer-logo md:max-w-[150px] max-w-[110px] mb-4">
            <img src="{{ get_file($themeSettings['footer_logo'] ?? '') }}" alt="logo" class="w-full h-full object-cover" loading="lazy">
          </div>
          <p class="text-gray-400 mb-4"> {!! $themeSettings['footer_description'] ?? '' !!}
          </p>
          <div class="flex gap-4">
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
            <h2 class="font-semibold text-lg mb-4">{{ $footer_menu->title }}</h2>
            <ul class="space-y-2">
              @php
                $menuItems = getNavMenu($footer_menu->menu ?? '');
              @endphp
              @if (!empty($menuItems))
                @foreach ($menuItems as $menu)
                <li><a href="{{ $menu['url'] ?? '#' }}"  class="text-gray-400 hover:text-white">{{ $menu['title'] ?? '' }}</a></li>
                @endforeach
              @endif
            </ul>
          </div>
          @endforeach
        @endif
        @if ($themeSettings['footer_contact_status'] && $themeSettings['footer_contact_status'] == '1')
        <div>
          <h2 class="font-semibold text-lg mb-4">{{ $themeSettings['footer_contact_title'] ?? '' }}</h2>
          <ul class="space-y-2">
            <li class="flex items-center text-gray-400 gap-2">
              <i class="fas fa-map-marker-alt"></i>  {{ $themeSettings['footer_contact_address'] ?? '' }}
            </li>
            <li class="flex items-center text-gray-400 gap-2">
              <i class="fas fa-phone"></i><a href="tel:+{{ $themeSettings['footer_contact_phone'] ?? '' }}" class="text-gray-400">{{ $themeSettings['footer_contact_phone'] ?? '' }}</a>
            </li>
            <li class="flex items-center text-gray-400 gap-2">
              <i class="fas fa-envelope"></i>
              <a href="mailto:{{ $themeSettings['footer_contact_email'] ?? '' }}" class="text-gray-400">{{ $themeSettings['footer_contact_email'] ?? '' }}</a>
            </li>
          </ul>
        </div>
        @endif
      </div>
      @if ($themeSettings['footer_copy_right_status'] && $themeSettings['footer_copy_right_status'] == '1')
      <div class="border-t border-gray-800 pt-4 md:pt-8 text-center">
        <p class="text-gray-400">{{ $themeSettings['footer_copy_right_description'] ?? '' }}</p>
      </div>
      @endif
    </div>
  </footer>
@endif 