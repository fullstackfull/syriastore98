<!DOCTYPE html>
{{-- GAP-760 / J197. This FALLBACK storefront layout carried no `dir`, while all three theme copies
     of this same file carry one, computed from `$currantLang` against `ar` and `he`. (The
     expression is not quoted here: an echo written inside a Blade comment is a compiler hazard this
     project has measured three 500s from.) The theme's copy wins via `Theme::set()` -> `prependLocation()`, so this one renders only for a
     store that resolves to no theme view at all -- which is why the omission was invisible. It is
     corrected here rather than left, because the same change fixed the missing-stylesheet link two
     lines below and leaving half of one defect is what "Do not defer known invalid markup
     indefinitely" (J197) refuses. --}}
<html lang="{{ \App\Support\Html\DocumentDirection::lang($currantLang ?? null) }}" dir="{{ \App\Support\Html\DocumentDirection::dir($currantLang ?? null) }}">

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
    {{-- GAP-760. THE CONDITIONAL LINK NAMED A FILE THAT EXISTS IN NO THEME.
         Measured: `find themes public -name rtl-main-style.css` returns NOTHING; the only RTL
         stylesheet anywhere is `themes/stylique/assets/css/rtl.css`. So for `ar` and `he` this page
         loaded NO theme stylesheet at all -- `storefront-powertranz/ar` computed a body background of
         `rgba(0,0,0,0)` against `/en`'s white. Giving the document `dir` (J197) without this would have
         MIRRORED an unstyled page, which looks like a new defect rather than the old one.
    
         THE ANSWER IS THE PRODUCT'S OWN, not a choice between GAP-760's three candidates. All THREE
         theme copies of `front_end/layouts/app.blade.php` -- the ones a shopper really loads, since
         `Theme::set()` -> `prependLocation()` makes the theme's copy win -- link `main-style.css`
         UNCONDITIONALLY and carry `dir` on `<html>`: one stylesheet for both directions, with `dir`
         doing the mirroring. That is what the line below now does.
    
         AND THE REGISTER'S CELL WAS WRONG ABOUT THIS CANDIDATE, which is why it was safe to take: it
         called it "recording the present behaviour rather than fixing it". That is true for `en` and
         FALSE for `ar` -- on `ar` the conditional loaded the missing file and nothing else, so making
         the link unconditional restores a stylesheet that was absent. Measured both ways in
         `tests/Support/bin/measure-payment-document-mode.cjs`. --}}
    <link rel="stylesheet" href="{{ asset('themes/' . $currentTheme . '/assets/css/main-style.css') }}">
  {{-- GAP-095. The keyboard layer: the skip link's styling and a visible focus indicator.
       AFTER the theme sheet ON PURPOSE -- the theme sheets set `outline: none` with no replacement
       and Tailwind's runtime CDN injects `outline-none` later still, so an earlier sheet of equal
       specificity loses on source order.

       THIS LAYOUT LOADS NEITHER `store-syria-ds.css` NOR the appearance script -- it is the only
       one of the four that omits `front_end.partials.appearance`, measured 2026-11-25 -- so the
       `--ss-*` tokens are undefined here and the layer's `var()` fallbacks are what paint. The
       ring is still visible; it just does not re-theme. Not corrected here: adding the design
       system to a layout that `Theme::set()` makes unreachable (config('theme.active') is always
       set, so a theme root is always prepended) would be an unmeasurable change. --}}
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
    <style>
        {!! $storecss ?? '' !!}
    </style>
    @stack('page-style')

    <script src="{{ asset('js/jquery.min.js') }}"></script>
    <link rel="stylesheet" href="{{ asset('assets/css/plugins/select2.min.css') }}">
    <script src="{{ asset('assets/js/plugins/select2.min.js') }}"></script>
</head>

<body>
    {{-- GAP-095. FIRST IN THE BODY, so Tab reaches it before the header. WCAG 2.4.1. --}}
    @include('front_end.partials.skip-link')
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
  @if($currantLang == 'ar' || $currantLang == 'he')
  <script src="{{ asset('themes/' . $currentTheme . '/assets/js/rtl-custom.js') }}"></script>
  @else
  <script src="{{ asset('themes/' . $currentTheme . '/assets/js/custom.js') }}"></script>
  @endif
   <!--Theme Routes Script-->
    
    <!--scripts end here-->
   @if ($message = Session::get('success'))
        <script>
            var site_url = $('meta[name="base-url"]').attr('content');
            {{-- P1-SEC-22 (b). This line used to interpolate the flashed message UNESCAPED, inside single
             quotes, into a JavaScript string literal -- so an apostrophe ended the literal and a closing
             script tag ended the block. An injection sink, not merely an HTML-escaping gap. Js::from()
             emits a JSON literal INCLUDING its own quotes, which is why the surrounding ones are gone.
             (The vulnerable construct is deliberately not spelled out here: a docblock that quotes what
             a ratchet greps for makes the ratchet satisfiable by prose, which this project records.) --}}
            notifier.show('Success', {{ \Illuminate\Support\Js::from($message) }}, 'success', site_url +
                '/public/assets/images/notification/ok-48.png', 4000);
        </script>
    @endif

    @if ($message = Session::get('error'))
        <script>
            var site_url = $('meta[name="base-url"]').attr('content');
            notifier.show('Error', {{ \Illuminate\Support\Js::from($message) }}, 'danger', site_url +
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
</body>
</html>
