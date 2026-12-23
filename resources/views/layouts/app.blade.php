@php
    if(auth()->user() && auth()->user()->type == 'admin') {
        $setting = getAdminAllSetting();
        $supperadminSetting = \App\Models\Setting::where('name', 'disable_lang')->where('created_by', 1)->pluck('value', 'name')->toArray();
        $setting['disable_lang'] = $supperadminSetting['disable_lang'] ?? null;
    } else {
        $setting = getSuperAdminAllSetting();
    }
    $SuperadminData = getSuperAdminAllSetting();
    $cust_darklayout = \App\Models\Utility::GetValueByName('cust_darklayout');
    if ($cust_darklayout == '') {
        $setting['cust_darklayout'] = 'off';
    }

    $cust_theme_bg = \App\Models\Utility::GetValueByName('cust_theme_bg');
    if($cust_theme_bg == ''){
        $setting['cust_theme_bg'] = 'on';
    }

    $SITE_RTL = \App\Models\Utility::GetValueByName('SITE_RTL');
    if($SITE_RTL == ''){
        $setting['SITE_RTL'] = 'off';
    }

    /*
     * P2.5-BR-02 -- the PLATFORM DEFAULT is the Store Syria brand, not theme-3.
     *
     * This branch is the one a store takes when it has never chosen a colour, which is every
     * store until a merchant opens Brand Settings. It used to hand back `theme-3` (#10B77F, a
     * green at hue 160 degrees) -- 29.5 degrees outside the logo's own 189.4-218.9 gradient. So
     * the design system's components painted the brand blue while the sidebar, the active nav
     * item and every .btn-primary beside them stayed green: two identities on one page, which is
     * worse than either on its own. Measured in the running admin before and after.
     *
     * `custom-color` is the host's OWN mechanism for this -- public/css/custom-color.css drives
     * 39 selectors off `--color-customColor`, the active sidebar item among them -- so nothing in
     * packages/workdo/ or assets/css/ is edited to achieve it.
     *
     * A STORE THAT HAS PICKED A COLOUR IS UNAFFECTED. White-labelling is a product feature; the
     * two branches below still read $setting['color'] and still win. Only the fallback moves.
     */
    if (!isset($setting['color'])) {
        $themeColor = 'custom-color';
        $color = \App\Support\Branding\StoreSyriaBrand::CHROME_DEFAULT;
    } elseif (isset($setting['color_flag']) && $setting['color_flag'] == 'true') {
        $themeColor = 'custom-color';
        $color = $setting['color'];
    } else {
        if (!in_array($setting['color'], ['theme-1','theme-2','theme-3','theme-4','theme-5','theme-6','theme-7','theme-8','theme-9','theme-10'])) {
            $themeColor = 'custom-color' ?? 'theme-3';
            $color = $setting['color'];
        } else {
            $themeColor = $setting['color'] ?? 'theme-3';
            $color = $setting['color'];
        }

    }

    if(auth()->user() && auth()->user()->language) {
        $setting['currantLang'] = auth()->user()->language;
    } else {
        $setting['currantLang'] = 'en';
    }

    if ($setting['currantLang'] == 'ar' || $setting['currantLang'] == 'he') {
        $setting['SITE_RTL'] = 'on';
    }

    /* THE RAIL PREFERENCE IS RESOLVED HERE, NOT INSIDE THE `<body>` TAG, AND THE REASON IS A
       MEASURED REGRESSION RATHER THAN A STYLE OPINION.
       `->get(...)` CONTAINS A `>`. Written inline as
       `data-ss-rail="{{ app(...::class)->get(...) }}"` it put that character inside the opening
       tag, and every census of the form `/<body[^>]*\sdata-ss-…/` then stops at it -- the
       `[^>]*` cannot reach any attribute declared after `data-ss-rail`. MEASURED 2026-12-01:
       `ToastContrastTest` and `DataTableEmptyStateTest` both went red on a layout that still
       carries all 14 attributes, each reporting that an attribute was "no longer on <body>".
       Hoisting the call removes the whole hazard class instead of patching two regexes, and
       `BodyTagCarriesNoBlockingAngleBracketTest` pins it. */
    $ssRailPreference = app(\App\Services\WorkspacePreferences::class)
        ->get(\App\Services\WorkspacePreferences::RAIL);
@endphp

<!DOCTYPE html>
{{-- P2-01-11: data-ss-theme is set SERVER-SIDE here, not only by the opt-in
     include at layouts/includes/store-syria-ds.blade.php.

     That include is per-page (dashboard, attribute_option, previews), but the
     SIDEBAR is rendered by this layout on EVERY page -- so sidebar rules that
     need to know the theme could not rely on it. Setting the attribute here
     makes the theme known to CSS on every page, with no script and no
     flash-of-wrong-theme.

     `data-ss-theme-source="host"` is set with it on purpose: the brand-settings
     page swaps #main-style-link's href live, and the include's sync() only
     removes an attribute whose source is "host". Omitting it would leave a
     stale data-ss-theme="dark" behind when a merchant toggles to light without
     reloading. --}}
<html lang="{{ str_replace('_', '-', ($setting['currantLang'] ?? app()->getLocale())) }}" dir="{{ isset($setting['SITE_RTL']) && $setting['SITE_RTL'] == 'on' ? 'rtl' : 'ltr' }}" id="html-dir-tag"
    @if (isset($setting['cust_darklayout']) && $setting['cust_darklayout'] == 'on') data-ss-theme="dark" data-ss-theme-source="host" @endif>
<head>
    <meta charset="utf-8">
    {{-- P2.5-WAVE-21. `user-scalable=0` asked the browser to prevent zooming, which is WCAG 2.1
         SC 1.4.4 Resize Text wherever it is honoured -- Chrome on Android honours it unless the
         person has turned on "Force enable zoom". Read off the RENDERED page during a phone-width
         pass, not grepped: the tag reached every merchant screen.

         `minimal-ui` went with it: an iOS 7.1-only token, removed in iOS 8 in 2014.

         Ratchet: Tests\Unit\Ui\ViewportAllowsZoomTest, which also pins the twelve out-of-phase
         views that still carry the token so the set cannot grow unnoticed. --}}
    <meta name="viewport" content="width=device-width, initial-scale=1" />
    <meta http-equiv="X-UA-Compatible" content="IE=edge" />
    <meta name="author" content="WorkDo.io" />
    <meta name="base-url" content="{{ URL::to('/') }}">
    <meta name="csrf-token" content="{{ csrf_token() }}">

    <meta name="title" content="{{ isset($SuperadminData['metatitle']) ? $SuperadminData['metatitle'] : 'EcommerceGo' }}">
    <meta name="keywords" content="{{ isset($SuperadminData['metakeyword']) ? $SuperadminData['metakeyword'] : 'EcommerceGo, Store with Multi theme and Multi Store' }}">
    <meta name="description" content="{{ isset($SuperadminData['metadesc']) ? $SuperadminData['metadesc'] : 'Discover the efficiency of EcommerceGo, a user-friendly web application by Workdo.io.'}}">

    <!-- Open Graph / Facebook -->
    <meta property="og:type" content="website">
    <meta property="og:url" content="{{ config('app.url') }}">
    <meta property="og:title" content="{{ isset($SuperadminData['metatitle']) ? $SuperadminData['metatitle'] : 'EcommerceGo' }}">
    <meta property="og:description" content="{{ isset($SuperadminData['metadesc']) ? $SuperadminData['metadesc'] : 'Discover the efficiency of EcommerceGo, a user-friendly web application by Workdo.io.'}} ">
    <meta property="og:image" content="{{ get_file(isset($SuperadminData['metaimage']) ? $SuperadminData['metaimage'] : 'storage/uploads/ecommercego-saas-preview.png')  }}{{'?'.time() }}">

    <!-- Twitter -->
    <meta property="twitter:card" content="summary_large_image">
    <meta property="twitter:url" content="{{ config('app.url') }}">
    <meta property="twitter:title" content="{{ isset($SuperadminData['metatitle']) ? $SuperadminData['metatitle'] : 'EcommerceGo' }}">
    <meta property="twitter:description" content="{{ isset($SuperadminData['metadesc']) ? $SuperadminData['metadesc'] : 'Discover the efficiency of EcommerceGo, a user-friendly web application by Workdo.io.'}} ">
    <meta property="twitter:image" content="{{ get_file(isset($SuperadminData['metaimage']) ? $SuperadminData['metaimage'] : 'storage/uploads/ecommercego-saas-preview.png')  }}{{'?'.time() }}">

    <title>{{ isset($setting['title_text']) ? $setting['title_text'] : config('platform.brand_name') }} - @yield('page-title') </title>

    <link rel="stylesheet" href="{{ asset('assets/css/plugins/select2.min.css') }}">
    {{-- P2.5-DESIGN-B. The fallback was `uploads/logo/favicon.png`, which does not exist, so the
         browser tab carried no icon at all -- MEASURED as a 404 on every admin screen. The shipped
         Store Syria mark takes its place. `?timestamp=' . time()` is gone with it: a favicon
         re-fetched on every page load is the one request a browser should never have to make
         twice. A merchant's own upload still busts its cache, on the FILE's mtime; and it is
         stat-ed first, because `get_file()` returns a well-formed URL whether or not the file is
         there. --}}
    @php
        $ssFavicon = isset($setting['favicon']) ? get_file($setting['favicon']) : null;
        $ssFaviconFile = $ssFavicon
            ? public_path(ltrim((string) parse_url($ssFavicon, PHP_URL_PATH), '/'))
            : null;
        $ssFaviconHost = $ssFavicon ? parse_url($ssFavicon, PHP_URL_HOST) : null;
        $ssHasFavicon = $ssFavicon && (
            (! empty($ssFaviconHost) && $ssFaviconHost !== request()->getHost())
            || is_file($ssFaviconFile)
        );
        $ssFaviconBust = ($ssHasFavicon && $ssFaviconFile && is_file($ssFaviconFile))
            ? '?v=' . filemtime($ssFaviconFile)
            : '';
    @endphp
    <link rel="icon" type="image/png" sizes="64x64"
          href="{{ $ssHasFavicon ? $ssFavicon . $ssFaviconBust : asset('assets/images/brand/store-syria-favicon-64.png') }}" />
    <link rel="apple-touch-icon" sizes="180x180"
          href="{{ $ssHasFavicon ? $ssFavicon . $ssFaviconBust : asset('assets/images/brand/store-syria-touch-icon.png') }}" />

    <!-- notification css -->
    <link rel="stylesheet" href="{{ asset('assets/css/plugins/notifier.css') }}">
    <link rel="stylesheet" href="{{ asset('assets/css/plugins/bootstrap-switch-button.min.css') }}">
    <!-- datatable css -->
    <link rel="stylesheet" href="{{ asset('assets/css/plugins/style.css') }}">
    <link rel="stylesheet" href="{{ asset('css/custom-color.css') }}">
    <!-- Fonts -->
    <!-- font css -->
    <link rel="stylesheet" href="{{ asset('/assets/fonts/tabler-icons.min.css') }}">
    <link rel="stylesheet" href="{{ asset('/assets/fonts/feather.css') }}">
    <link rel="stylesheet" href="{{ asset('/assets/fonts/fontawesome.css') }}">
    <link rel="stylesheet" href="{{ asset('/assets/fonts/material.css') }}">
    <link rel="stylesheet" href="{{ asset('assets/css/customizer.css') }}">
    {{-- P2-A-01: `asset('public/...')` resolves to /public/..., which 404s -- the docroot IS
         public/, so the segment is doubled. See the note on the RTL-dark sheet below. --}}
    <link rel="stylesheet" href="{{ asset('assets/css/plugins/dropzone.css') }}" type="text/css" />

    @if (isset($setting['cust_darklayout']) && isset($setting['SITE_RTL']) && $setting['cust_darklayout'] == 'on' && $setting['SITE_RTL'] == 'on')
        {{--
            P2-A-01. ARABIC + DARK MODE LOADED NO STYLESHEET AT ALL.

            `asset('public/assets/css/rtl-style-dark.css')` resolves to
            `/public/assets/css/rtl-style-dark.css`, and the docroot already IS `public/`, so the
            segment is doubled and the request 404s. MEASURED against the running application:
            that url answers 404 while `/assets/css/rtl-style-dark.css` answers 200, and the file
            is on disk at `public/assets/css/rtl-style-dark.css`.

            `#main-style-link` is THE layout stylesheet, so an Arabic merchant with dark mode on
            got the admin with no layout CSS: no sidebar, the language menu rendered as a bare
            bulleted list, every link blue and underlined. Found in a screenshot of the running
            application; the three sibling branches use the correct unprefixed form, so this one
            was simply wrong.

            THE WIDER PATTERN IS NOT FIXED HERE. `asset('public/...')` appears about 100 times
            across 32 view files -- payment pages, theme layouts, the marketplace -- and a sweep
            of those is a different blast radius with different callers to verify. Recorded in
            the ledger. What is fixed is the admin layout, which is this phase's own surface.
        --}}
        <link rel="stylesheet" href="{{ asset('assets/css/rtl-style-dark.css') }}" id="main-style-link">
        <link rel="stylesheet" href="{{ asset('css/rtl-custom.css') }}{{ '?v=' . time() }}"  id="main-style-custom-link">
        <link rel="stylesheet" href="{{ asset('css/rtl-loader.css') }}{{ '?v=' . time() }}" >
    @elseif(isset($setting['cust_darklayout']) && $setting['cust_darklayout'] == 'on')
        <link rel="stylesheet" href="{{ asset('assets/css/style-dark.css') }}" id="main-style-link">
        <link rel="stylesheet" href="{{ asset('css/custom.css') }}{{ '?v=' . time() }}"  id="main-style-custom-link">
        <link rel="stylesheet" href="{{ asset('css/loader.css') }}{{ '?v=' . time() }}" >
    @elseif(isset($setting['SITE_RTL']) && $setting['SITE_RTL'] == 'on')
        <link rel="stylesheet" href="{{ asset('assets/css/style-rtl.css') }}" id="main-style-link">
        <link rel="stylesheet" href="{{ asset('css/rtl-custom.css') }}{{ '?v=' . time() }}"  id="main-style-custom-link">
        <link rel="stylesheet" href="{{ asset('css/rtl-loader.css') }}{{ '?v=' . time() }}" >
    @else
        <link rel="stylesheet" href="{{ asset('assets/css/style.css') }}" id="main-style-link">
        <link rel="stylesheet" href="{{ asset('css/custom.css') }}{{ '?v=' . time() }}"  id="main-style-custom-link">
        <link rel="stylesheet" href="{{ asset('css/loader.css') }}{{ '?v=' . time() }}" >
    @endif

    {{-- P2-01-20. AFTER the @if, so it covers all four theme combinations with one line.

         The host theme suppresses the focus ring for EVERY element —
         `public/assets/css/style.css:15685` is `*:focus { outline: none; }`, and the same rule is
         in all four stylesheets the branches above choose between. That left every control which
         is not a design-system component with no focus indicator, on every admin page, across all
         70 vendored modules.

         This restores it for KEYBOARD navigation only, via `:focus-visible`, so a pointer user
         sees exactly what they see today. See the file's own header for why it is a restoration
         rather than deleting the theme's rule, and why it cannot live in store-syria-ds.css. --}}
    <link rel="stylesheet" href="{{ asset('css/store-syria-a11y.css') }}{{ '?v=' . time() }}"
          id="ss-a11y-style-link">

    {{-- P2-01-11: the design system is loaded for EVERY admin page now, not
         only the screens that opt in via layouts/includes/store-syria-ds.blade.php.

         Why it moved: the sidebar is shared chrome rendered by this layout on
         every page, and its workspace chip and nav-group headings are
         design-system components (.ss-workspace, .ss-navgroup, built in
         P2-01-1). Opting in per screen would have left them unstyled almost
         everywhere — which is how the first attempt at this ended up with a
         SECOND, duplicate copy of the chip's CSS in custom.css that then
         collided with the real one.

         Why that is safe for all 70 WorkDo modules: NO SELECTOR IN
         store-syria-ds.css CAN MATCH AN ELEMENT OUTSIDE THE DESIGN SYSTEM.
         That is the operative property, and
         `Tests\Unit\Ui\DesignSystemStylesheetScopeTest` is what checks it:
         every selector in the file must be CONFINED by an `.ss-` class or a
         `data-ss-` attribute somewhere in it, so it cannot match an element
         the design system does not own. The test parses the real stylesheet
         and asserts the count it parsed, so it cannot pass by matching
         nothing; bite-tested by adding `.card-body { … }`, which it names.

         THIS COMMENT USED TO CARRY THAT INVENTORY ITSELF, and the inventory is
         why the test now exists. It listed eight shapes and a count of RTL
         rules; measuring the file turns up twenty-four distinct subject shapes
         (`th`, `td`, `tr:hover`, `summary`, `img`, `td::before`, …) and a
         different RTL count, and P2-03-1 then added rules it did not mention.
         A list of this kind drifts every time somebody edits the stylesheet
         and nothing notices — CLAUDE.md records the same lesson about the
         skills section being "wrong in both directions". So the list is gone
         and the property is asserted instead.

         The subtlety the list did get right, and worth keeping: the stricter
         claim "every selector's SUBJECT carries an `.ss-` class" is FALSE
         here. `.ss-sort-list .ui-sortable-placeholder` targets jQuery UI's own
         class, and the twenty-four shapes above are bare element subjects.
         Every one is confined by an ancestor, which is why the test asserts
         confinement rather than the subject.

         No existing markup in the application uses an `.ss-` class, so nothing
         that was already on the page is restyled. Re-check this if the design
         system's standing rule — never style a bare element selector — is ever
         relaxed.

         NOT COVERED BY ANY OF THAT: this slice also adds host-selector rules
         to public/css/custom.css and rtl-custom.css —
         `.dash-sidebar .sidebar-input` and its `.form-control` — which really
         do restyle the host's sidebar search row on every admin page. They are
         confined to `.dash-sidebar` and justified by a measurement recorded
         beside them, but they are a host change and are not made safe by
         anything written above.

         The per-screen include remains and is now a no-op duplicate link on
         those screens; it is kept so a screen outside this layout (guest,
         theme_layout) can still opt in. --}}
    <link rel="stylesheet" href="{{ asset('css/store-syria-ds.css') }}?v={{ \App\Support\DesignSystemAssets::version('css/store-syria-ds.css') }}">
    {{-- P2-04-5. The BEHAVIOUR follows the stylesheet into the layout, for the same reason the
         stylesheet was promoted: a screen that uses a design-system component should not also
         have to remember an include. The order list's quick-preview panel is the case that
         forced it -- order/index.blade.php never opted in, so the panel rendered and opened with
         an empty body and the fetch never ran, measured across eight screenshot combinations.

         `defer`, so it does not block the parse, and dependency-free, so order does not matter.
         The file guards itself against a second execution, because the opt-in partial is still
         included by dashboard.blade.php and attribute_option/index.blade.php and a repeated
         <script src> runs again rather than being skipped. --}}
    <script defer src="{{ asset('js/store-syria-ds.js') }}?v={{ \App\Support\DesignSystemAssets::version('js/store-syria-ds.js') }}"></script>

    {{-- P2-A-02. THE DARK-MODE HOOK, in <head> and on every admin page.

         The host does not mark dark mode with a class: it swaps `#main-style-link` between
         style.css, style-dark.css, style-rtl.css and rtl-style-dark.css server-side. This reads
         that same signal and publishes it as `data-ss-theme`, so a first-party stylesheet can
         have a dark-only rule at all -- custom.css is loaded in BOTH light and dark, which is
         why the Phase 02 contrast fixes could not previously be scoped.

         The identical logic has always been in layouts/includes/store-syria-ds.blade.php, but
         that partial is included by exactly two views, so every other admin screen had no hook.
         Running in both places is harmless: it is idempotent and only ever sets a value it
         itself would remove. Inline and in <head>, after #main-style-link exists and before the
         body paints, so there is no flash of light cards in a dark admin. --}}
    <script>
        (function () {
            var html = document.documentElement;
            var main = document.getElementById('main-style-link');
            if (!main) { return; }
            var sync = function () {
                if (/style-dark\.css/.test(main.getAttribute('href') || '')) {
                    html.setAttribute('data-ss-theme', 'dark');
                    html.setAttribute('data-ss-theme-source', 'host');
                } else if (html.getAttribute('data-ss-theme-source') === 'host') {
                    html.removeAttribute('data-ss-theme');
                    html.removeAttribute('data-ss-theme-source');
                }
            };
            sync();
            if (window.MutationObserver) {
                new MutationObserver(sync).observe(main, { attributes: true, attributeFilter: ['href'] });
            }
        })();
    </script>

    <link rel="stylesheet" href="{{ asset('assets/css/plugins/flatpickr.min.css') }}">

    <link rel="stylesheet" href="{{ asset('assets/css/summernote/summernote-bs4.css') }}">



    <link rel="stylesheet" href="{{ asset('css/emojionearea.min.css') }}">
    <link rel="stylesheet" href="{{ asset('css/calendar.css') }}">
    <link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" integrity="sha384-sHL9NAb7lN7rfvG5lfHpm643Xkcjzp4jFvuavGOndn6pjVqS6ny56CAt3nsEVT4H" crossorigin="anonymous"/>


    <!-- Scripts -->

    <style>
        {!! isset($setting['storecss']) ? $setting['storecss'] :  '' !!}

        :root {
            /* P1-SEC-80 round 3 (C-1): the store's colour is a stored value; StoreColour prints a colour and nothing else */
            --color-customColor: {{ \App\Support\Branding\StoreColour::forCss($color ?? null, 'linear-gradient(141.55deg, rgba(240, 244, 243, 0) 3.46%, #ffffff 99.86%)') }};
            --bs-custom-color-border: {{ \App\Support\Branding\StoreColour::forCss($color ?? null, '#ffff') }};
        }

        #storeList {
            display: none;
        }

        .dropdown-menu.show #storeList {
            display: block;
        }
        .select2-container {
            width: 100% !important;
        }
        .select2-container--default .select2-results__option--highlighted[aria-selected] {

        }
        .note-link-unlink-sample #commanModel{
            display: none !important;
        }
        .note-modal-footer {
            height: 50px;
        }

    </style>
     @if (app()->getLocale() == 'ar' || app()->getLocale() == 'he')
        <style>
            .select2-selection__rendered {
                float : right;
            }

        </style>
    @else
        <style>
        .select2-selection__rendered {
            float : left;
        }
        </style>
    @endif
    @stack('css')

    {!! isset($setting['storejs']) ? $setting['storejs'] :  '' !!}

</head>

{{-- LOCALISED STRINGS THE PAGE'S SCRIPTS NEED, on the element they are read from.
     P2.5-WAVE-22 + P2.5-WAVE-6a

     `data-ss-label-table-options` (WAVE-22) was the first: the design-system script builds the
     DataTables control-bar disclosure, and `.dataTable-top` does not exist in any view, so the
     label cannot be written where the button is. This comment used to say it was "the one
     localised string the design-system script needs". IT IS NO LONGER THE ONLY ONE, and leaving
     that sentence standing would have been a claim that cannot be true -- which this project
     treats as a defect in its own right.

     `data-ss-dt-*` (WAVE-6a) are the seven simple-datatables labels. Same shape of problem, same
     answer: the library's `td.dataTables-empty`, its search box and its pager are all created at
     RUNTIME and exist in no view, so the words cannot be written where they are used. An earlier
     version of WAVE-6a put them in `<head>` as `<meta name="dt-*">`, reasoning from `base-url`.
     That was the wrong precedent -- `base-url` and `csrf-token` are transport facts, not
     user-facing copy -- and the right one was 300 lines below it, here, plus
     `partision/command-palette.blade.php:35-38`, which carries four translated strings as
     `data-ss-*-text` on the element that consumes them. Two prefixes in two homes with no rule
     between them is the kind of debt that is cheap now and expensive later.

     EVERY ONE IS READ WITH A FALLBACK, so a layout that omits them degrades to the library's own
     English rather than to a blank control. --}}
{{-- `data-ss-admin` MARKS THE MERCHANT SHELL, and it exists so the design system can reach a
     host element that is appended to <body> outside every `.ss-` container -- today the notifier
     toast, which the plugin creates with `document.body.appendChild`.

     IT IS NOT DECORATION AND IT IS NOT A SPARE HOOK. DesignSystemStylesheetScopeTest requires
     every selector in store-syria-ds.css to be confined by an `.ss-` class or a `data-ss-`
     attribute, and `data-ss-theme` cannot serve: MEASURED, it is set only in dark mode and reads
     `null` in light, so a rule hung on it would fix half the themes. The other always-present
     attribute on this element is `data-ss-label-table-options`, a TRANSLATED LABEL -- hanging a
     stylesheet's scope on a label string couples the toast's legibility to a translation key that
     a later author could rename without ever seeing what broke.

     Only this layout carries it. `layouts/guest.blade.php`, `theme_layout.blade.php`, the
     storefront and the vendored LandingPage do not, which is what keeps `store-syria-ds.css` off
     checkout and the public website. Pinned by ToastContrastTest. --}}
{{-- P02-G5: `data-ss-rail` carries the EMPLOYEE's stored choice to the inline bootstrap below.

     An ATTRIBUTE and not an inline `{!! !!}` on purpose. The first version printed the value raw
     into the script, which is a correct thing to do with `json_encode` output and still the wrong
     choice here: it adds a raw-print site to `UnescapedOutputCensusTest`'s inventory, which then
     has to carry a disposition for a value that never needed one. An escaped attribute is a
     cheaper way to say the same thing, and `WorkspacePreferences::get()` already answers only
     from a closed vocabulary. Empty means "this employee has expressed no preference". --}}
<body class="{{ $themeColor ?? 'theme-3'}}"
      data-ss-rail="{{ $ssRailPreference }}"
      data-ss-admin
      data-ss-label-table-options="{{ __('Table options') }}"
      data-ss-dt-no-rows="{{ __('Nothing here yet') }}"
      data-ss-dt-no-rows-body="{{ __('Records will appear in this table as they are created.') }}"
      data-ss-dt-no-results="{{ __('No results match your search') }}"
      data-ss-dt-no-results-body="{{ __('Try a shorter term, or clear the search to see everything.') }}"
      data-ss-dt-search="{{ __('Search...') }}"
      data-ss-dt-per-page="{{ __('{select} entries per page') }}"
      data-ss-dt-info="{{ __('Showing {start} to {end} of {rows} entries') }}"
      {{-- CHOICES.JS, which ships its own English UI strings and is initialised from
           `public/js/custom.js` -- a static file that cannot call `__()`. Measured on the Arabic
           testimonial modal: the remove-X on a multi-select read `Remove item`, and the field's
           placeholder read `Please Select`. NOTHING IN THIS REPOSITORY SAID EITHER, which is why
           no translation sweep had found them; the library injects them.

           Carried as data attributes for the same reason the DataTables strings above are: it is
           the one place a static script can read a translated string from. --}}
      data-ss-choices-remove="{{ __('Remove item') }}"
      data-ss-choices-placeholder="{{ __('Please Select') }}"
      data-ss-choices-no-results="{{ __('No results found') }}"
      data-ss-choices-no-choices="{{ __('No choices to choose from') }}"
      data-ss-choices-select="{{ __('Press to select') }}">
    {{-- P2-01-11: restore the collapsed rail BEFORE the sidebar paints.

         This is inline and first-in-body rather than in store-syria-nav.js for
         one reason: a deferred script runs after first paint, so the merchant
         would see the full-width sidebar appear and then snap to the rail on
         every single page load. Three lines here, no flash.

         It only ever ADDS a class the host stylesheets already define
         (38 `.minimenu` rules in each of style.css, style-dark.css and
         style-rtl.css).

         TWO SOURCES, IN THIS ORDER: the EMPLOYEE's own session first, the
         DEVICE's localStorage second. P02-G5, 2026-12-01.

         The second was the only source until now, and localStorage is a
         browser-GLOBAL slot: two employees sharing a terminal shared one rail
         state, so whoever collapsed it decided for whoever signed in next.
         `WorkspacePreferences` holds the same value in the employee's own
         session, keyed by store, so that no longer happens.

         THE PREVIOUS COMMENT HERE ARGUED THE OPPOSITE AND ITS REASON WAS
         REFUTED BY MEASUREMENT. It read: "localStorage is the right store for
         this and not a users column: it is a per-DEVICE layout preference, and
         a merchant who collapses the rail on a laptop has said nothing about
         their phone." Measured in the shipped stylesheets: of the 38
         `.minimenu` rules, the only ones inside a `@media` block are three at
         `max-width: 1024px` that NEUTRALISE the collapsed layout
         (`margin-left: 0`, `left: 0`, `left: 0`) and one at `min-width: 1024px`.
         So below 1024px the class changes nothing a merchant can see, and the
         phone that argument was protecting is unaffected by the choice.

         `null` IS NOT `'expanded'`, and the distinction is the whole reason
         there are two sources: it means this employee has expressed no
         preference in this session, which is what lets the device answer
         instead. An employee who deliberately expands the rail stores
         `'expanded'` and the device's older `'collapsed'` is correctly ignored.

         WHAT IS STILL OPEN, said here rather than left to be rediscovered: a
         session dies at logout, so the preference does not follow an employee
         to another device. Closing that needs a durable per-employee store, and
         the only owner decision in this area (2026-10-27) authorises a small
         migration FOR FAVOURITES in isolated dev and test environments.
         Extending it to a second table is the owner's call -- escalated, with
         this measurement attached.

         Wrapped in try/catch because localStorage throws, not returns null, in
         a private window with site data blocked. --}}
    <script>
        (function () {
            /* The employee's own choice, rendered into `<body data-ss-rail>` above. An empty
               attribute means they have expressed none, which is NOT the same as 'expanded'. */
            var rail = document.body.getAttribute('data-ss-rail') || null;

            if (rail === null) {
                try { rail = localStorage.getItem('ss-nav-rail'); } catch (e) {}
            }

            if (rail === 'collapsed') {
                document.body.classList.add('minimenu');
            }
        })();
    </script>

    {{-- P2-A-03 / ledger F9. A READABLE LABEL ON THE MERCHANT'S OWN BRAND COLOUR.

         THE DEFECT: `.dash-item.active > .dash-link` is `#fff` on `var(--theme-color)`, so the
         merchant's CURRENT LOCATION was the least legible label on the screen. On the default
         theme-3 (#10B77F) that measures 2.59:1 against a 4.5:1 requirement, at every width,
         desktop included -- measured in the running application, all four
         light/dark x LTR/RTL configurations.

         WHY THIS AND NOT A NEW COLOUR: `--theme-color` is the merchant's brand -- ten presets
         plus a colour picker -- so there is no single safe value, and the ledger recorded F9 as
         an owner decision for that reason. This changes NO brand colour. The background stays
         exactly what the merchant chose; only the LABEL flips to whichever of white or
         near-black is readable on it, which is what a contrast-aware design system does and
         needs no global policy.

         MEASURED ACROSS ALL TEN PRESETS: white wins on six, near-black on four, and every one
         of the ten reaches AA under this rule -- the worst becomes 4.90:1, where six of them
         were previously below 4.5:1. A custom picker colour is handled by the same arithmetic
         rather than by a lookup table, so it cannot be a theme nobody checked.

         FIRST-IN-BODY, like the rail above and for the same reason: `--theme-color` is declared
         on `:root .theme-N`, i.e. on this BODY element, so it cannot be read from <head>, and a
         deferred script would let the unreadable label paint first. It only ever SETS a custom
         property; if it throws or is blocked, the CSS falls back to #fff and the screen is
         exactly what it is today. --}}
    <script>
        (function () {
            try {
                var raw = getComputedStyle(document.body).getPropertyValue('--theme-color').trim();
                if (!raw) { return; }

                /* WHAT THE PICKER CAN ACTUALLY EMIT -- wider than the two hex shapes this read
                   until 2026-12-13, and the gap was not academic. `StoreColour::isValid()` is the
                   rule the settings handler asks before it writes `color`, and it accepts a 3-to-8
                   digit hex, a colour NAME, and `rgb()`/`rgba()` whose components may be
                   PERCENTAGES. Three shapes therefore reached this script and none of them parsed:

                     a name (`yellow`)      -> matched nothing, early return, and the CSS fallback
                                               arm is `#fff`: white on yellow measures 1.07:1.
                     `rgb(95%, 95%, 90%)`   -> parseFloat read 95, 95, 90, i.e. a near-BLACK brand,
                                               so white was chosen for a near-WHITE fill: 1.13:1.
                     `#abcd`, `#aabbccdd`   -> matched nothing, the same early return as a name.

                   PARSED rather than guarded against, because the early return is not a safe
                   default: it leaves a literal ink standing on a fill nobody measured. The two
                   regexes stay FIRST so the widget's own `#rrggbb` costs nothing, and the canvas is
                   asked only for what they cannot read -- it normalises every colour the browser
                   itself accepts, names and `hsl()` among them, and answers null for a value that
                   is not a colour at all, which is the one case that still returns. */
                var channels = function (value) {
                    var hex = value.replace('#', '');
                    if (/^[0-9a-f]{3,4}$/i.test(hex)) {
                        return [0, 1, 2].map(function (i) { return parseInt(hex[i] + hex[i], 16); });
                    }
                    if (/^[0-9a-f]{6}$/i.test(hex) || /^[0-9a-f]{8}$/i.test(hex)) {
                        return [0, 2, 4].map(function (i) { return parseInt(hex.slice(i, i + 2), 16); });
                    }
                    var m = value.match(/rgba?\(([^)]+)\)/i);
                    if (!m) { return null; }
                    var parts = m[1].split('/')[0].split(/[\s,]+/).filter(function (p) { return p !== ''; });
                    if (parts.length < 3) { return null; }
                    return parts.slice(0, 3).map(function (p) {
                        var n = parseFloat(p);
                        return p.indexOf('%') >= 0 ? n * 2.55 : n;
                    });
                };

                var normalise = function (value) {
                    var ctx = null;
                    try { ctx = document.createElement('canvas').getContext('2d'); } catch (err) { ctx = null; }
                    if (!ctx) { return null; }
                    ctx.fillStyle = '#010203';
                    ctx.fillStyle = value;
                    return ctx.fillStyle === '#010203' ? null : ctx.fillStyle;
                };

                var rgb = channels(raw);
                if (!rgb) {
                    var resolved = normalise(raw);
                    rgb = resolved ? channels(resolved) : null;
                }
                if (!rgb || rgb.length !== 3 || rgb.some(function (v) { return isNaN(v); })) { return; }

                /* CLAMPED AND ROUNDED ONCE, here, so every arithmetic below reads a real channel.
                   The validator's own pattern is `\d{1,3}`, so `rgb(300, 0, 0)` is a value a store
                   may keep; CSS clamps it to 255 when it PAINTS, and an unclamped 300 here would
                   put the luminance above 1 and pick the ink for a colour that does not exist. */
                rgb = rgb.map(function (v) { return Math.min(255, Math.max(0, Math.round(v))); });

                // WCAG 2.x relative luminance, then the standard contrast ratio against each
                // candidate. Choosing by ratio rather than by a luminance threshold is what
                // makes the mid-tone brands (#008ecc, #0c7785) come out right.
                var lum = function (c) {
                    var s = c.map(function (v) {
                        v = v / 255;
                        return v <= 0.03928 ? v / 12.92 : Math.pow((v + 0.055) / 1.055, 2.4);
                    });
                    return 0.2126 * s[0] + 0.7152 * s[1] + 0.0722 * s[2];
                };
                var ratio = function (a, b) {
                    var la = lum(a), lb = lum(b);
                    return (Math.max(la, lb) + 0.05) / (Math.min(la, lb) + 0.05);
                };

                var WHITE = [255, 255, 255];
                var INK = [17, 24, 28];   // near-black, not pure black: softer on a mid tone

                /* THE INK ON THE BRAND FILL: of white and the near-black, whichever MEASURES
                   higher on the merchant's own colour -- and then, if even that one misses AA, the
                   dark candidate is darkened towards black until it clears, which is the same move
                   as the two loops below and not a new idea.

                   WHY THE THIRD STEP EXISTS, measured 2026-12-13 over the whole space the picker
                   can emit rather than over the ten presets: the two fixed candidates CROSS at
                   4.23:1, so a brand near the crossover is handed the better of two failures.
                   6.17% of the colour cube is in that band (39,244 of 636,056 sampled), the worst
                   case is 4.23:1 at rgb(156,99,192), and `#787878` -- which `<input type="color">`
                   emits as readily as any other value -- came out at 4.42:1. The crossover figure
                   was ALREADY asserted, by
                   SharedChromeBrandInkContrastTest::test_the_script_rule_cannot_move_a_brand_that_white_already_cleared,
                   which used it to prove that a brand white already cleared cannot move. The
                   consequence for a brand INSIDE the band was never drawn, and the ten presets and
                   the platform default all sit outside it, so no sampled measurement could show it.

                   DARKENING THE NEAR-BLACK RATHER THAN WIDENING IT TO PURE BLACK FOR EVERYONE: the
                   step runs only when both candidates fail, so every brand that resolved an ink
                   before resolves the SAME ink now -- which is what keeps that file's
                   seven-unchanged / four-changed reading true -- while white against pure black
                   covers the whole cube at a worst case of 4.58:1, so the loop always terminates
                   with AA met. Integer steps, so no float accumulation decides a label's colour. */
                var hexOf = function (c) {
                    return '#' + c.map(function (v) { return ('0' + v.toString(16)).slice(-2); }).join('');
                };

                var onbrand = ratio(WHITE, rgb) >= ratio(INK, rgb) ? WHITE : INK;

                if (ratio(onbrand, rgb) < 4.5) {
                    var steps = 25;
                    var k = 0;
                    while (k <= steps) {
                        onbrand = INK.map(function (v) { return Math.round(v * (steps - k) / steps); });
                        if (ratio(onbrand, rgb) >= 4.5) { break; }
                        k = k + 1;
                    }
                }

                document.documentElement.style.setProperty('--ss-onbrand', hexOf(onbrand));

                /* AND THE BRAND AS LINK TEXT ON A LIGHT SURFACE, which is the same defect
                   pointing the other way: the breadcrumb link is `var(--theme-color)` on the
                   page background, and on theme-3 that measures 2.48:1.

                   DARKENED TOWARDS BLACK, WHICH KEEPS THE HUE. Only the lightness moves, and
                   only until AA is met -- measured across the ten presets, SIX ARE ALREADY
                   ABOVE 4.5:1 AND COME OUT UNCHANGED (the loop exits on the first test). The
                   four that need it land between 4.51:1 and 4.73:1, close to the threshold
                   rather than washed out. The brand colour itself is untouched: this is a
                   separate property used only where the brand is TEXT, so every fill, border
                   and badge keeps the merchant's exact colour. */
                var PAGE = [249, 250, 251];
                var scale = 1;
                var text = rgb;
                while (scale > 0.05) {
                    text = rgb.map(function (v) { return Math.round(v * scale); });
                    if (ratio(text, PAGE) >= 4.5) { break; }
                    scale -= 0.02;
                }
                document.documentElement.style.setProperty(
                    '--ss-brand-ontext',
                    'rgb(' + text[0] + ',' + text[1] + ',' + text[2] + ')'
                );

                /* AND THE SAME THING ON THE DARK PAGE, which the loop above cannot serve.
                   It darkens against a hard-coded LIGHT page, so for a merchant whose colour is
                   already dark it exits on its FIRST test and returns the brand UNCHANGED. That
                   is correct on white and is the entire defect on a dark surface.

                   MEASURED across six merchant screens, reading --theme-color off the live body:
                   light 0 of 44 brand-as-text sites fail, DARK 34 OF 35 -- /setting contributes
                   20, its whole tab rail. Store Syria's own #335da8 is 2.22:1 there.

                   custom.css said dark needed no change ("the BRIGHT brand colour is already
                   compliant there"). That was measured on the DEFAULT theme-3 green, #10B77F at
                   5.34:1, and is true of it. It is not true of a darker brand, and this product
                   ships one.

                   LIFTED TOWARDS WHITE, WHICH KEEPS THE HUE, and only until AA is met -- the
                   mirror of the loop above, not a new idea. Against the CARD surface, not the
                   page: both were measured (page rgb(34,36,44), card rgb(41,42,51)) and for
                   light text the LIGHTER one is the harder, so a value that clears the card
                   clears the page too. Computing against the page would under-shoot every card,
                   which is where the failing text actually sits.

                   The brand colour itself is untouched, exactly as above: this is a separate
                   property used only where the brand is TEXT, so every fill, border and badge
                   keeps the merchant's exact colour. */
                var DARK_SURFACE = [41, 42, 51];
                var lift = 0;
                var dark = rgb;
                while (lift <= 1) {
                    dark = rgb.map(function (v) { return Math.round(v + (255 - v) * lift); });
                    if (ratio(dark, DARK_SURFACE) >= 4.5) { break; }
                    lift += 0.02;
                }
                document.documentElement.style.setProperty(
                    '--ss-brand-ontext-dark',
                    'rgb(' + dark[0] + ',' + dark[1] + ',' + dark[2] + ')'
                );
            } catch (e) {}
        })();
    </script>

    {{--
        WS A7 / B6 -- THE SKIP LINK, and it is the first focusable element on every merchant
        screen. `.ss-skip-link` has existed in the design system since the beginning
        (public/css/store-syria-ds.css:1585, commented "first focusable element on a page,
        invisible until focused") and was rendered by NOTHING -- a repo-wide search for call sites
        found zero. So a keyboard user reached the main content only by tabbing through the whole
        sidebar, on all ~150 merchant screens.

        IT GOES HERE, BEFORE BOTH CHROME INCLUDES, and the first version of this got it wrong: it
        sat below them, which is why it had to be MOVED rather than merely written. There is no
        positive `tabindex` in this layout or in the sidebar, header and workspace-chip partials, so
        tab order IS dom order -- a link emitted after the two includes is reached only after the
        brand link, the workspace chip, the sidebar search, the rail toggle, every
        entitlement-gated anchor from `getMenu()` and the header's 25 focusables. It skipped
        nothing.

        BUT NOT FIRST CHILD OF <body>: the two inline scripts above must stay first-in-body, and
        for a reason stated at each of them -- the rail-restore runs before paint so the sidebar
        does not snap, and the on-brand label colour is read off this BODY element. Neither is
        focusable, so neither costs a Tab stop. "Before the chrome" is the requirement; "first
        child" is not.

        AND IT HAD TO BE PAINTED IN FRONT, which is the half a markup move alone would have got
        wrong. `.ss-skip-link` is absolute in the root stacking context and the chrome is fixed at
        z-index 1026 in the same context, so at the old `--ss-z-sticky` (1020) the first Tab would
        have focused an element behind an opaque #1c232f panel -- no visible focus indicator at all,
        in either direction, since `inset-inline-start` mirrors exactly as the fixed sidebar does.
        `--ss-z-skip-link` (store-syria-ds.css) is the token that clears it.

        `#ss-main` carries `tabindex="-1"` so the browser moves focus there rather than only
        scrolling, which is the half of a skip link that is usually missed.
    --}}
    <a class="ss-skip-link" href="#ss-main">{{ __('Skip to main content') }}</a>

    @include('partision.sidebar')

    @include('partision.header')

    <!-- [ Main Content ] start -->
    <div class="dash-container">
        <div class="dash-content" id="ss-main" tabindex="-1">
           <!-- [ breadcrumb ] start -->
           <div class="page-header mb-md-4 mb-3">
                <div class="page-block d-flex align-items-center justify-content-between gap-3 flex-wrap">
                        <div class="page-header-wrp">
                            <div class="page-header-title">
                                {{-- `</h2>`, not `</h4>`: the opening tag is h2 and the close
                                     was h4, on every merchant screen. Browsers recover from it,
                                     so nothing broke visibly -- but the DOM a screen reader and
                                     any heading-order audit walk was malformed.

                                     PACKAGE A, 2026-11-06. IT IS NOW AN h1, AND THERE WAS NO h1
                                     ON ANY MERCHANT PAGE BEFORE THIS. Measured on /dashboard: the
                                     visible heading sequence read
                                     [3,3,3,3,3,2,2,2,2,2,2,4,4,4,5,4,4,6,...] -- the five sidebar
                                     zone captions at h3, then the page's own title at h2, then two
                                     SKIPS, h2->h4 and h4->h6. `grep -rn "<h1"` over the whole
                                     layout chain returned nothing. So every one of the 152 views
                                     that set `@section('page-title')` described itself to a screen
                                     reader and to every heading audit as a SUBSECTION of a document
                                     that had no subject.

                                     `class="h3"` is kept, so the rendered type scale does not move
                                     by a pixel: this is an outline change, not a visual one.

                                     AND IT IS NOW CONDITIONAL, which fixes a second defect found
                                     while making the first. The block was unconditional, so a view
                                     that sets no page-title rendered an EMPTY heading --
                                     `notification/index.blade.php` renders its own
                                     `<x-ss.page-header>` (which correctly emits an h1) and sets no
                                     section, so it had an empty h2 above a real h1. As an h1 that
                                     would have been two h1s, one of them blank. `@hasSection` reads
                                     BOTH `@section('x', 'y')` and `@section('x') … @endsection`,
                                     verified on the running application rather than assumed: the
                                     dashboard uses the inline form at dashboard.blade.php:3.

                                     The sidebar's zone captions stay h3 and that is deliberate --
                                     see the rejected alternative in
                                     PHASE-2.5-PACKAGE-A-REPORT-AR.md. --}}
                                @hasSection('page-title')
                                <h1 class="h3 mb-0 ss-scope ss-page-title">@yield('page-title')</h1>
                                @endif
                                {{-- WS C: AN OPT-IN SUBTITLE, and it is opt-in on purpose.
                                     `x-ss.page-header` has carried a `store` prop since P2-01-11
                                     — "the store name is restated here on screens where knowing
                                     which store you are editing matters" — but exactly ONE view
                                     in the repository renders that component, while 334 set
                                     `@section('page-title')`. So the mechanism existed and
                                     reached nothing. `@hasSection` means a screen that defines
                                     no subtitle renders exactly the markup it rendered before:
                                     no empty element, no spacing change, nothing to re-measure
                                     on 333 screens. --}}
                                @hasSection('page-subtitle')
                                    <p class="ss-scope ss-page-header__subtitle mb-0">@yield('page-subtitle')</p>
                                @endif
                            </div>
                            @if (\Request::route()->getName() != 'dashboard')
                                {{-- P2-01-14 / WS A3: the ONE breadcrumb, for all 107 merchant
                                     screens. This was Bootstrap's `<ul class="breadcrumb">`, whose
                                     `--bs-breadcrumb-item-active-color` and
                                     `--bs-breadcrumb-divider-color` are BYTE-IDENTICAL in
                                     style.css and style-dark.css -- one colour cannot be legible
                                     in both themes, which is F151. The component's tokens are
                                     redefined per theme. Each screen still supplies only its own
                                     trail; Home lives in the component so it cannot drift. --}}
                                <x-ss.breadcrumb>@yield('breadcrumb')</x-ss.breadcrumb>
                            @endif
                        </div>
                        <div class="page-header-icon d-flex flex-wrap gap-2">
                            @yield('action-button')
                        </div>
                </div>
            </div>
            <!-- [ breadcrumb ] end -->
            {{-- PHASE 06 CTRL-003 — what the platform is telling its merchants, above the content
                 of whatever screen they are on.

                 ONE LINE, AND IT RENDERS NOTHING WHEN THERE IS NOTHING LIVE. The component is
                 wrapped entirely in `@if ($announcements !== [])`, so with no live announcement
                 this layout emits exactly the markup it emitted before — no wrapper, no margin,
                 nothing to re-measure on 334 screens in two themes and two directions.
                 `MaintenanceAnnouncementTest` asserts that absence by its marker, in both
                 directions, because "the banner is not there" and "the banner is there and empty"
                 look identical to a status assertion.

                 HERE AND NOT IN THE SIDEBAR OR THE HEADER: a maintenance window is time-critical
                 and belongs where the merchant's eye already is, above the page they opened. And
                 HERE AND NOT ON THE STOREFRONT: `CTRL-003`'s announcements are the platform
                 talking to its tenants, not to their shoppers — and CLAUDE.md records that a
                 storefront layout change must be made in FOUR places, which is a different
                 decision with a different audience. --}}
            <x-ss.maintenance-notice />
            @yield('content')
        </div>
    </div>
    <!-- [ Main Content ] end -->

    @if (\Request::route()->getName() != 'pos.index')
        <div id="commanModel" class="modal fade" tabindex="-1" role="dialog" aria-labelledby="modelCommanModelLabel"
            aria-hidden="true">
            <div class="modal-dialog">
                <div class="modal-content ">
                    <div class="modal-header">
                        <h4 class="modal-title" id="modelCommanModelLabel"></h4>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="{{ __('Close') }}"></button>
                    </div>
                    <div class="modal-body"></div>
                </div>
            </div>
        </div>

        {{-- WS C: ITS OWN LABEL id. Both modals named `modelCommanModelLabel`, so the id
             appeared twice on every admin page and this modal's accessible name resolved to the
             FIRST modal's (empty) title element -- a screen reader opening the nested dialog was
             told the name of the dialog underneath it, or nothing at all. `custom.js:76` sets the
             text through `#commanModelOver .modal-title`, by class and scoped to this modal, so
             the id is used by nothing but the ARIA reference it was breaking. --}}
        <div id="commanModelOver" class="modal fade" tabindex="-1" role="dialog" aria-labelledby="modelCommanModelOverLabel"
        aria-hidden="true">
            <div class="modal-dialog">
                <div class="modal-content ">
                    <div class="modal-header">
                        <h4 class="modal-title" id="modelCommanModelOverLabel"></h4>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="{{ __('Close') }}"></button>
                    </div>
                    <div class="modal-body"></div>
                </div>
            </div>
        </div>
    @else
        <div class="modal fade" id="commonModal" tabindex="-1" role="dialog" aria-labelledby="exampleModalLabel"
        aria-hidden="true">
            <div class="modal-dialog" role="document">
                <div class="modal-content">
                    <div class="modal-header">
                        <h5 class="modal-title" id="exampleModalLabel"></h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="{{ __('Close') }}"></button>
                    </div>
                    <div class="modal-body">
                    </div>
                </div>
            </div>
        </div>
    @endif


    <div id="loader" class="loader-wrapper" style="display: none;">
        <span class="site-loader"> </span>
        <h3 class="loader-content"> {{ __('Loading . . .') }} </h3>
    </div>

    {{-- P2.5-PKG-A-02 -- `partision/settingPopup.blade.php` WAS DELETED, NOT MOVED.

         It rendered a 62-line Bootstrap modal into EVERY merchant page, and it was dead on four
         counts, each one checked rather than assumed:

          - UNREACHABLE. It carried `id="notification-modal"`, and a repository-wide search for
            that id outside the file itself returns only CSS rules for the class -- no
            `data-bs-target`, no `data-bs-toggle`, no `new bootstrap.Modal`, nothing in any first-
            party or WorkDo javascript. No merchant could open it.
          - NON-FUNCTIONAL. Its five switches had no `name`, sat in no `<form>`, and posted to no
            action; its "Save changes" button had no handler. Toggling anything did nothing.
          - UNTRANSLATED, and broken in English as shipped: a heading reading "  settings" with a
            doubled space and no noun, "you get lettest content at a time when data will updated",
            "Automaticaly take backup as par schedule". On every page, in Arabic too.
          - IN THE WAY. `OrderDetailControlNamesTest` had to scope its label census around this
            partial's labels, and said so in its docblock. It cost real work and returned none.

         It also held three of the five remaining feather icons and squatted on an id the real
         notifications feature shipped in P2-06-3 would naturally want.

         NOTHING OF VALUE WAS LOST: no function, no data field, no permission, no workflow -- there
         was none to preserve. Sixty-odd DOM nodes leave every admin page with it. --}}
    {{-- P2-06-2: the global search palette, once per admin page. --}}
    {{-- P2-01-19 — THE "GENERATE WITH AI" SURFACE, AS A SIDE PANEL INSTEAD OF A SECOND MODAL.

         Nineteen buttons across sixteen create/edit views carried the nested-dialog attribute
         (spelled out in AjaxPopupContractRatchetTest rather than here, because that ratchet counts
         raw occurrences and would count this comment),
         which `custom.js:72` loads into `#commanModelOver` and opens OVER the modal those views are
         themselves rendered in -- two stacked dialog levels, which the master prompt asks to
         eliminate. They now open this panel, which is a sibling of the modal rather than a child of
         it, so there is never a second dialog level.

         DECLARED HERE, NOT IN THE SIXTEEN VIEWS, and that is the reason it works: those views are
         fetched by AJAX INTO the modal's body, so a panel declared inside one of them would be
         nested in the very dialog this change exists to get out of. The layout is already rendered
         and sits outside it.

         ONE PANEL, ONE TITLE: all nineteen buttons carried the same `data-title`
         ("Generate Content With AI"), measured rather than assumed, so a fixed title loses nothing.

         The AJAX contract is untouched -- same `route('generate', [...])` per site, now in
         `data-ss-panel-url`, which the design system's panel loads with its own loading and error
         states. Each site's permission gate (`currentPlan->enable_chatgpt == 'on'`) is unchanged. --}}
    {{-- F259. THE ONE PANEL OF FOUR THAT PASSED NO STRINGS, so an Arabic merchant was shown the
         hardcoded English in `public/js/store-syria-ds.js:228` and `:248` — "Loading…" and "This
         could not be loaded." — inside a `dir="rtl"` document. The other three
         (`order/index.blade.php:118`, `notification/index.blade.php:152`,
         `product/index.blade.php:57`) all pass both through `__()`; the component's own docblock
         warns about exactly this, because the JS has no translator and cannot have one. --}}
    <x-ss.panel id="ai-generate"
                :title="__('Generate Content With AI')"
                :loading-text="__('Generating…')"
                :error-text="__('This could not be generated. Please try again.')" />

    @include('partision.command-palette')

    @include('partision.footerlink')
    @stack('scripts')
    @stack('custom-script')
    @stack('custom-script1')
    <script type="text/javascript">
        function setActiveTheme(themeColor) {
            // Update the --active-theme-border variable based on the theme number
            document.documentElement.style.setProperty('--active-theme-border', `var(--bs-${themeColor}-border)`);
        }
        setActiveTheme("{{$themeColor}}");

        /*
         * SELECT2'S OWN STRINGS, IN THE MERCHANT'S LANGUAGE.
         *
         * Measured on the Arabic testimonial modal: the remove-X on a multi-select carried the
         * title `Remove item` -- Select2's built-in English default, injected into the DOM by
         * `public/assets/js/plugins/select2.min.js`, not by any view in this repository. Nothing
         * in the application said it, which is why no translation pass had ever found it.
         *
         * Set as DEFAULTS rather than per-init on purpose: eight files call `.select2(...)`, and
         * patching each would leave the ninth caller English. `defaults.set` applies to every
         * init on the page, including ones added later.
         *
         * The strings come from `__()` so they follow the page's locale rather than being
         * hardcoded Arabic -- the reverse mistake (Arabic literals with no `.tr`) is one this
         * project has already had to undo in the Flutter status sheet.
         */
        if ($.fn.select2 && $.fn.select2.defaults) {
            $.fn.select2.defaults.set('language', {
                removeItem: function () { return @json(__('Remove item')); },
                noResults: function () { return @json(__('No results found')); },
                searching: function () { return @json(__('Searching...')); },
                inputTooShort: function () { return @json(__('Please enter more characters')); },
            });
        }

        $(document).ready(function(){
            if ($('.select2').length > 0) {
                $('.select2').select2({
                    tags: true,
                    createTag: function (params) {
                      var term = $.trim(params.term);
                      if (term === '') {
                        return null;
                      }
                      return {
                        id: term,
                        text: term,
                        newTag: true
                      };
                    }
                });
            }
        })
        </script>
    <script>
        function add_more_choice_option(i, name) {
            // Create a safe CSS selector by removing special characters
            var safe_i = i.toString().replace(/[^a-zA-Z0-9_-]/g, '_');

        $('#attribute_options').append(
            '<div class="card oprtion"><div class="card-body "><input type="hidden" class="abd" name="attribute_no[]" value="' +
            i + '"><input type="hidden" class="abd" name="option_no[]" value="' + i + '">' +

            '<div class="row">' +
            '<div class="form-group col-lg-6 col-12">' +
            '<label for="choice_attributes" class="col-6">' + $('<div>').text(name).html() + ':</label></div>' + // P1-SEC-80: `name` is the attribute's text() read back from the DOM; escape it before it becomes markup again

            '<div class="form-group col-lg-6 col-12 d-flex justify-content-end all-button-box">' +
            '<a href="#" class="btn btn-sm btn-primary add_attribute btn-badge" data-ajax-popup="true" data-title="{{ __('Add Attribute Option') }}" data-size="md" ' +
            'data-url="{{ route('product-attribute-option.create') }}/' + i + '" ' +
            'data-toggle="tooltip">' +
            '<i class="ti ti-plus">{{ __('Add Attribute Option') }}</i></a></div></div>' +

            '<div class="row parent-clase">' +
            '<div class="form-group col-12">' +
            '<div class="form-chec1k form-switch p-0">' +
            '<input type="hidden" name="visible_attribute_' + i + '" value="0">' +
            '<input type="checkbox" class="form-check-input attribute-form-check" name="visible_attribute_' + i +
            '" id="visible_attribute_' + safe_i + '" value="1">' +
            '<label class="form-check-label" for="visible_attribute_' + safe_i + '"></label>' +
            '<label for="visible_attribute_' + safe_i + '" class=""> Visible on the product page</label></div>' +

            ' <div style="margin-top: 9px;"></div>' +

            '<div class="for-variation_data form-chec1k form-switch p-0 d-none use_for_variation" id="use_for_variation_' + safe_i + '"  data-id="' +
            i + '">' +
            '<input type="hidden" name="for_variation_' + i + '" value="0">' +
            '<input type="checkbox" class="form-check-input input-options attribute-form-check enable_variation_' +
            safe_i + '" name="for_variation_' + i + '" id="for_variation_' + safe_i + '" value="1" data-id="' + i +
            '" data-enable-variation=" enable_variation_' + safe_i + ' ">' +
            '<label class="form-check-label" for="for_variation_' + safe_i + '"></label>' +
            '<label for="for_variation_' + safe_i + '" class=""> Used for variations</label></div>' +
            '</div>' +

            '<div class="form-group col-12">' +
            '<select class="col-6 form-control attribute attribute_option_data" name="attribute_options_' + i +
            '[]" __="{{ __('Enter choice values') }}"  data-role="" multiple id="attribute' + safe_i +
            '" data-id="' + i + '" required ></select></div></div>' +

            '</div></div>');

        if ($('.enable_product_variant').prop('checked') == true) {
            $(".use_for_variation").removeClass("d-none");
        }

        comman_function();
    }
    $(document).on('click', '.note-btn', function () {
        var ariaLabel = $(this).attr('aria-label');
        if (ariaLabel === 'Link (CTRL+K)' || ariaLabel === 'Edit') {
            $('body').addClass('note-link-unlink-sample');
        }
    });
    $(document).on('click', '.close, .note-link-btn', function () {
        $('body').removeClass('note-link-unlink-sample');
    });

    $('#sideBarsearch').on('keyup', function () {
        let value = $(this).val().toLowerCase().trim();

        /* P2.5-WAVE-4a. A SEARCH THAT MATCHES NOTHING MUST SAY SO.
           Measured before this: a non-matching term took `.dash-navbar > .dash-item` from 13
           visible to 0 and the five zone headings from 5 to 0, leaving the sidebar blank with no
           message -- indistinguishable from a broken page. The element is rendered server-side in
           partision/sidebar.blade.php (this script cannot call `__()`), carries
           role="status" aria-live="polite", and is revealed only when the count really is zero. */
        let $empty = $('#ss-sidebar-search-empty');

        function announce(matches, term) {
            if (!$empty.length) { return; }

            if (matches === 0 && term !== "") {
                /* `.text()`, NOT `.html()`: this is merchant-typed input going back onto the
                   merchant's own page. */
                $empty.find('.dash-search-empty__term').text('"' + $('#sideBarsearch').val().trim() + '"');
                $empty.removeClass('ss-visually-hidden').prop('hidden', false);
            } else {
                $empty.addClass('ss-visually-hidden').prop('hidden', true);
            }
        }

        if (value === "") {
            // If input is empty, show all
            $('.dash-navbar > .dash-item').show();
            $('.dash-submenu').hide();
            announce(-1, "");
            return;
        }

        let ssMatches = 0;

        $('.dash-navbar > .dash-item').each(function () {
            let $item = $(this);
            let isMatch = false;

            // Main menu match
            let mainText = $item.find('> .dash-link .dash-mtext').text().toLowerCase();
            if (mainText.includes(value)) {
                isMatch = true;
            }

            // Submenu match
            $item.find('.dash-submenu .dash-item').each(function () {
                let $subItem = $(this);
                let subText = $subItem.find('.dash-link').text().toLowerCase();

                if (subText.includes(value)) {
                    isMatch = true;
                    $subItem.show();
                } else {
                    $subItem.hide();
                }
            });

            if (isMatch) {
                ssMatches++;
                $item.show();
                $item.find('.dash-submenu').show();
            } else {
                $item.hide();
            }
        });

        announce(ssMatches, value);
    });
</script>
    @if (Session::has('success'))
        <script>
            {{-- P1-SEC-22 (b). This line used to interpolate the flashed message UNESCAPED, inside single
             quotes, into a JavaScript string literal -- so an apostrophe ended the literal and a closing
             script tag ended the block. An injection sink, not merely an HTML-escaping gap. Js::from()
             emits a JSON literal INCLUDING its own quotes, which is why the surrounding ones are gone.
             (The vulnerable construct is deliberately not spelled out here: a docblock that quotes what
             a ratchet greps for makes the ratchet satisfiable by prose, which this project records.) --}}
            show_toastr('{{ __('Success') }}', {{ \Illuminate\Support\Js::from(Session::get('success')) }}, 'success');
        </script>
        <?php Session::forget('success'); ?>
    @endif

    @if (Session::has('error'))
        <script>
            show_toastr('{{ __('Error') }}', {{ \Illuminate\Support\Js::from(Session::get('error')) }}, 'error');
        </script>
        <?php Session::forget('error'); ?>
    @endif


    @php
        $setting = getSuperAdminAllSetting();
    @endphp
    @if (isset($setting['enable_cookie']) && $setting['enable_cookie'] == 'on')
        @include('layouts.cookie_consent')
    @endif
</body>

</html>
