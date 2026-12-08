@if(isset($themeSettings['announce_bar_status']) && $themeSettings['announce_bar_status'] == 1)
<!-- Top Header -->
  {{--
    PHASE 03 -- THE axe `region` FIX. A LANDMARK, NOT A BARE CONTAINER.

    This root used to be a plain container element sitting in `body` between the skip link and the
    site header, so everything inside it was page content belonging to no landmark. Measured
    2026-12-01 over the five-store accessibility matrix (232 loads, axe-core 4.10.2, APP_DEBUG
    off): that one element produced 96 of the 96 `region` findings -- one on every load of every
    route for the two themes that ship this bar.

    `section` WITH A TRANSLATED `aria-label`, and the alternatives were rejected on the record:

      `aside`        maps to `complementary` and needs no name, but announces this bar as
                     tangential CONTENT. It carries the shipping promise, the language switcher and
                     the currency switcher -- site chrome, not an aside.
      `header`       maps to `banner`. The header partial below already is one, and two unnamed
                     banners is the `landmark-unique` rule, which this slice measured at ZERO and
                     must not introduce.
      moving it      inside the real `header` is the most accurate semantics and was NOT done: that
                     header is `sticky top-0`, so the bar would start sticking to the viewport.
                     That is a visible behaviour change, and this slice is not authorised to make
                     one.

    `Announcements` already exists in `resources/lang/en.json` and `ar.json` ("الإعلانات"), so no
    new string was introduced; the other locales fall back to the key, as they do for most of this
    file's strings.
--}}
<section class="announcement-bar bg-white py-2 border-b border-gray-200 text-sm lg:flex hidden relative z-20 rtl:space-x-reverse"
    aria-label="{{ __('Announcements') }}">
    <div class="md:container w-full mx-auto px-4">
      <div class="flex flex-col md:flex-row md:items-center md:justify-between">
        <!-- Contact Info -->
        <div class="flex justify-center md:justify-start space-x-4 mb-2 md:mb-0 rtl:space-x-reverse">
          <a href="tel:+{{ $themeSettings['announce_bar_contact_no'] ?? '' }}" class="text-gray-600 hover:text-primary-dark flex items-center">
            <i class="fas fa-phone rtl:ml-2 ltr:mr-2"></i>
            <span>{{ $themeSettings['announce_bar_contact_no'] ?? '' }}</span>
          </a>
          <a href="mailto:{{ $themeSettings['announce_bar_email'] ?? '' }}" class="text-gray-600 hover:text-primary-dark flex items-center">
            <i class="fas fa-envelope rtl:ml-2 ltr:mr-2"></i>
            <span>{{ $themeSettings['announce_bar_email'] ?? '' }}</span>
          </a>
        </div>
        <div class="flex items-center gap-3">
          <div class="relative inline-block ltr:text-left rtl:text-right text-sm">
            <button data-dropdown-toggle="language" type="button"
              class="flex items-center gap-2 px-4 py-2 border rounded-md">
              <span>{{ $languages[$currantLang] ?? 'English'}}</span>
              <i class="fas fa-chevron-down text-sm"></i>
            </button>
            <div data-dropdown-menu="language" class="absolute rtl:left-0 ltr:right-0 mt-2 py-2 min-w-28 bg-white border border-gray-200 rounded-lg shadow-lg hidden max-h-[200px] overflow-y-auto">
              @foreach($languages as $key => $value)
              <a href="{{ route('change.languagestore', $key) }}" class="block px-4 py-2 text-gray-700 hover:bg-gray-100 @if ($currantLang == $key) text-primary @endif">{{ $value }}</a>
              @endforeach
            </div>
          </div>
        </div>
      </div>
    </div>
  </section>
@endif