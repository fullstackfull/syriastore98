<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) ?? 'en' }}" dir="{{ ($currantLang == 'ar' || $currantLang == 'he') ? 'rtl' : 'ltr' }}">

<head>
  <meta charset="UTF-8">
  {{-- M2-E a11y: `maximum-scale=1` blocked pinch-zoom (WCAG 1.4.4, axe meta-viewport,
       critical, every storefront page). Removed; nothing in the themes depends on it. --}}
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <meta name="author" content="{{ config('app.name') ?? Stylique }}">
  <meta name="base-url" content="{{ URL::to('/') }}">
  <meta name="csrf-token" content="{{ csrf_token() }}">
   {!! metaKeywordSetting($metakeyword ?? null,$metadesc ?? null,$metaimage ?? null,$slug) !!}
  <title>{{ storefrontPageTitle($__env->yieldContent('page-title')) }}</title>
  {{-- P03 ARABIC TYPEFACE. THE GOOGLE FONTS LINK THAT STOOD HERE FETCHED A FAMILY THIS THEME
       NEVER NAMES. All four storefront layouts carried the identical Poppins link; a
       comment-stripped census of `themes/` and `resources/views/front_end/` finds exactly ONE
       declaration of that family in the whole storefront, and it is greentic's. So on this layout
       the request downloaded a typeface no rule could use, on every page load, against the owner's
       2026-11-04 requirement of no runtime Google Fonts
       (`docs/design-system/TYPOGRAPHY-DECISION.md` §3, whose own table lists this file as the
       outstanding row). Removing it cannot move a glyph, and that is asserted rather than argued:
       the Latin glyph counts of this theme are measured before and after in
       `docs/development/phase-3/evidence/p03-arabic-typeface-2026-12-16/`.

       greentic's copy of this link is DELIBERATELY KEPT -- that theme really does render in
       Poppins, and dropping its only delivered face to tidy up a request would be changing a
       theme's identity on the strength of a performance argument nobody made. --}}
  <link rel="stylesheet" href="{{ asset('themes/' . $currentTheme . '/assets/css/all.min.css') }}">
  <link rel="stylesheet" href="{{ asset('themes/' . $currentTheme . '/assets/css/swiper-bundle.min.css') }}" />

  {{-- M2-A. The design system + the pre-paint appearance script. Deliberately BEFORE the theme
       sheet: the DS declares `--ss-*` on `:root`, so a theme that wants to override a token can,
       and the inline script sets `data-ss-theme` before anything paints. --}}
  @include('front_end.partials.appearance')

    <link rel="stylesheet" href="{{ asset('themes/' . $currentTheme . '/assets/css/main-style.css') }}">

  {{-- GAP-095. The keyboard layer: the skip link's styling and a visible focus indicator.
       AFTER `main-style.css` ON PURPOSE -- the theme sheets set `outline: none` with no
       replacement and Tailwind's runtime CDN injects `outline-none` later still, so an earlier
       sheet of equal specificity loses on source order. See the file's own header. --}}
  <link rel="stylesheet" href="{{ asset('css/storefront-keyboard.css') }}">

  <script src="{{ asset('themes/' . $currentTheme . '/assets/js/tailwind.js') }}"></script>

    <meta name="mobile-wep-app-capable" content="yes">
    <meta name="apple-mobile-wep-app-capable" content="yes">
    <meta name="msapplication-starturl" content="/">
    <!-- Favicon icon -->
    @php
        $favicon = $themeSettings['header_favicon'] ?? '';
        $faviconUrl = !empty($favicon) ? get_file($favicon) : asset('storage/uploads/logo/favicon.png');
    @endphp
    <link rel="icon" href="{{ $faviconUrl }}" type="image/x-icon" />
    <link rel="apple-touch-icon" href="{{ $faviconUrl }}">
    <link rel="apple-touch-icon" sizes="152x152" href="{{ $faviconUrl }}">
    <link rel="apple-touch-icon" sizes="180x180" href="{{ $faviconUrl }}">
    <link rel="apple-touch-icon" sizes="167x167" href="{{ $faviconUrl }}">
    @if ($store->enable_pwa_store == 'on')
        <link rel="manifest"
            href="{{ asset('storage/uploads/customer_app/store_' . $store->id . '/manifest.json') }}" />
    @endif
    @if (!empty($store->pwa_store($store->slug)->theme_color))
        <meta name="theme-color" content="{{ $store->pwa_store($store->slug)->theme_color }}" />
    @endif
    @if (!empty($store->pwa_store($store->slug)->background_color))
        <meta name="apple-mobile-web-app-status-bar"
            content="{{ $store->pwa_store($store->slug)->background_color }}" />
    @endif
    @stack('page-style')

    <script src="{{ asset('js/jquery.min.js') }}"></script>
    @if($currantLang == 'ar' || $currantLang == 'he')
        <link rel="stylesheet" href="{{ asset('assets/css/rtl-floating-wpp.min.css') }}">
    @else
        <link rel="stylesheet" href="{{ asset('assets/css/floating-wpp.min.css') }}">
    @endif
    <link rel="stylesheet" href="{{ asset('assets/css/plugins/select2.min.css') }}">
    <script src="{{ asset('assets/js/plugins/select2.min.js') }}"></script>
    @php
    $storecss = \App\Models\Setting::where('store_id', $store->id)
        ->where('name', 'storecss')
        ->value('value');
@endphp

@if(!empty($storecss))
    <style id="store-custom-css">
        {!! $storecss !!}
    </style>
@endif
{{-- P01-OWN-12 / owner decision D10: "prevent crossing into another merchant's or the operator's
     origin". A SECOND `storecss` BLOCK USED TO SIT HERE, reading
     `GetValueByName('storecss', getCurrentStore())`. `getCurrentStore()` answers for the VIEWER --
     it reads `current_store` off the default (`web`) guard, and storefront routes are in the `web`
     group with the session cookie path `/` -- so a merchant or the operator with a panel session
     had THEIR OWN store's CSS injected into whatever storefront they were looking at, measured on
     all three themes, alongside this store's. The block above already reads `$store->id`, the store
     the controller resolved from the route slug, so the duplicate is removed rather than repaired:
     repairing it would have rendered the same CSS twice. --}}
</head>

<body>
    {{-- GAP-095. FIRST IN THE BODY, so Tab reaches it before the header. WCAG 2.4.1. --}}
    @include('front_end.partials.skip-link')
    <div class="overlay" id="filter-overlay"></div>
   @include('front_end.partison.header')
    @if(isset($pixelScript))
        @foreach ($pixelScript as $script)
            <?= $script ?>
        @endforeach
    @endif

    {{-- GAP-095. THE MAIN LANDMARK. `@yield('content')` sat directly in <body> in all four
         layout copies, so the skip link had no target and a screen reader's landmark list was
         empty. `tabindex="-1"` is what makes the skip link move the KEYBOARD POSITION and not
         only the viewport. --}}
    <main id="ss-main" tabindex="-1">
    @yield('content')
    </main>
    @include('front_end.partison.footer')

    @include('front_end.jQueryRoute')
  <!-- Swiper JS -->

  <script src="{{ asset('themes/' . $currentTheme . '/assets/js/swiper-bundle.min.js') }}"></script>

  <script src="{{ asset('themes/' . $currentTheme . '/assets/js/custom.js') }}"></script>

   <!--Theme Routes Script-->

    <!--scripts end here-->
   @if ($message = Session::get('success'))
        <script>
            var site_url = $('meta[name="base-url"]').attr('content');
            notifier.show('Success', '{!! $message !!}', 'success', site_url +
                '/public/assets/images/notification/ok-48.png', 4000);
        </script>
    @endif

    @if ($message = Session::get('error'))
        <script>
            var site_url = $('meta[name="base-url"]').attr('content');
            notifier.show('Error', '{!! $message !!}', 'danger', site_url +
                '/public/assets/images/notification/high_priority-48.png', 4000);
        </script>
    @endif
    @include('front_end.hooks.footer_link')
    @stack('page-script')
    <script>

        function show_toastr(title, message, type) {
            var o, i;
            var icon = '';
            var cls = '';
            if (type == 'success') {
                cls = 'primary';
                notifier.show('Success', message, 'success', site_url + '/public/assets/images/notification/ok-48.png', 4000);
            } else {
                cls = 'danger';
                notifier.show('Error', message, 'danger', site_url + '/public/assets/images/notification/high_priority-48.png', 4000);
            }
        }
    </script>
    {{-- P01-OWN-12 / D10: the store is the PAGE's, not the viewer's -- see the note at the end of
         the <head> block for the measurement. `$store` is the route-resolved store this layout
         already dereferences for the PWA manifest. --}}
    @php
    $admin_js = \App\Models\Utility::GetValueByName('storejs', $store->id);
@endphp
@if(!empty($admin_js))
    <script>
        {!! $admin_js !!}
    </script>
@endif
</body>
</html>