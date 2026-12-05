@if (isset($themeSettings['announce_bar_status']) && $themeSettings['announce_bar_status'] == 1)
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
<section class="announcement-bar bg-primary py-2 text-white relative z-20 hidden lg:block"
    aria-label="{{ __('Announcements') }}">
    <div class="container mx-auto px-4">
        <div class="flex items-center justify-between gap-3">
            <p>
                <i class="fas fa-truck ltr:mr-2 rtl:ml-2"></i>{{ $themeSettings['announce_bar_support_title'] ?? __('Free shipping on orders over $50!') }} 
                <a href="{{ route('page.product-list',$slug) }}">{{ $themeSettings['announce_bar_button_text'] ?? __('Shop now') }}</a>
            </p>
            <div class="flex items-center gap-3">
                <div class="relative inline-block text-left text-sm">
                    <button data-dropdown-toggle="language" type="button"
                        class="flex items-center gap-2 px-4 py-2 border rounded-md">
                        <span>{{ Str::upper($currantLang) }}</span>
                        <i class="fas fa-chevron-down text-sm"></i>
                    </button>

                    <div data-dropdown-menu="language"
                        class="absolute right-0 mt-2 py-2 min-w-28 bg-white border border-gray-200 rounded-lg shadow-lg hidden max-h-[200px] overflow-y-auto">
                        @foreach ($languages as $code => $language)
                            <a href="{{ route('change.languagestore', [$code]) }}"
                                class="block px-4 py-2 text-gray-700 hover:bg-gray-100 @if ($language == $currantLang) active-language text-primary @endif">{{  ucFirst($language) }}
                            </a>
                        @endforeach
                    </div>
                </div>
            </div>
        </div>
    </div>
</section>
@endif