<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) ?? 'en' }}" dir="{{ ($currantLang == 'ar' || $currantLang == 'he') ? 'rtl' : 'ltr' }}">

<head>
  <meta charset="UTF-8">
  {{-- M2-E a11y: `maximum-scale=1` blocked pinch-zoom (WCAG 1.4.4, axe meta-viewport,
       critical, every storefront page). Removed; nothing in the themes depends on it. --}}
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <meta name="author" content="{{ config('app.name') ?? Greentic}}">
  <meta name="base-url" content="{{ URL::to('/') }}">
  <meta name="csrf-token" content="{{ csrf_token() }}">
   {!! metaKeywordSetting($metakeyword ?? null,$metadesc ?? null,$metaimage ?? null,$slug) !!}
  <title>{{ storefrontPageTitle($__env->yieldContent('page-title')) }}</title>
  <link
    href="https://fonts.googleapis.com/css2?family=Poppins:ital,wght@0,100;0,200;0,300;0,400;0,500;0,600;0,700;0,800;0,900;1,100;1,200;1,300;1,400;1,500;1,600;1,700;1,800;1,900&display=swap"
    rel="stylesheet">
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
    <link rel="icon" href="{{ get_file($themeSettings['header_favicon'] ?? '') }}" type="favicon" />
    <link rel="apple-touch-icon" href="{{ get_file($themeSettings['header_favicon'] ?? '') }}">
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
    <script>
        tailwind.config = {
            darkMode: ["class"],
            theme: {
                container: {
                    center: true,
                    padding: '2rem',
                    screens: {
                        'sm': '640px',
                        'md': '768px',
                        'lg': '1024px',
                        'xl': '1280px',
                        '2xl': '1400px'
                    }
                },
                extend: {
                    fontFamily: {
                        inter: ['Inter', 'sans-serif'],
                    },
                    colors: {
                        border: 'hsl(var(--border))',
                        input: 'hsl(var(--input))',
                        ring: 'hsl(var(--ring))',
                        background: 'hsl(var(--background))',
                        foreground: 'hsl(var(--foreground))',
                        primary: {
                            DEFAULT: 'hsl(var(--primary))',
                            foreground: 'hsl(var(--primary-foreground))'
                        },
                        secondary: {
                            DEFAULT: 'hsl(var(--secondary))',
                            foreground: 'hsl(var(--secondary-foreground))'
                        },
                        destructive: {
                            DEFAULT: 'hsl(var(--destructive))',
                            foreground: 'hsl(var(--destructive-foreground))'
                        },
                        muted: {
                            DEFAULT: 'hsl(var(--muted))',
                            foreground: 'hsl(var(--muted-foreground))'
                        },
                        accent: {
                            DEFAULT: 'hsl(var(--accent))',
                            foreground: 'hsl(var(--accent-foreground))'
                        },
                        popover: {
                            DEFAULT: 'hsl(var(--popover))',
                            foreground: 'hsl(var(--popover-foreground))'
                        },
                        card: {
                            DEFAULT: 'hsl(var(--card))',
                            foreground: 'hsl(var(--card-foreground))'
                        }
                    },
                    borderRadius: {
                        lg: 'var(--radius)',
                        md: 'calc(var(--radius) - 2px)',
                        sm: 'calc(var(--radius) - 4px)'
                    },
                    keyframes: {
                        'accordion-down': {
                            from: { height: '0' },
                            to: { height: 'var(--radix-accordion-content-height)' }
                        },
                        'accordion-up': {
                            from: { height: 'var(--radix-accordion-content-height)' },
                            to: { height: '0' }
                        },
                        'fade-in': {
                            '0%': {
                                opacity: '0',
                                transform: 'translateY(10px)'
                            },
                            '100%': {
                                opacity: '1',
                                transform: 'translateY(0)'
                            }
                        },
                        'pulse-gentle': {
                            '0%, 100%': { opacity: '1' },
                            '50%': { opacity: '0.8' }
                        }
                    },
                    animation: {
                        'accordion-down': 'accordion-down 0.2s ease-out',
                        'accordion-up': 'accordion-up 0.2s ease-out',
                        'fade-in': 'fade-in 0.3s ease-out',
                        'pulse-gentle': 'pulse-gentle 2s ease-in-out infinite'
                    }
                }
            }
        }
    </script>
    <script src="{{ asset('js/jquery.min.js') }}"></script>
    @if($currantLang == 'ar' || $currantLang == 'he')
        <link rel="stylesheet" href="{{ asset('assets/css/rtl-floating-wpp.min.css') }}">
    @else
        <link rel="stylesheet" href="{{ asset('assets/css/floating-wpp.min.css') }}">
    @endif
    <link rel="stylesheet" href="{{ asset('assets/css/plugins/select2.min.css') }}">
    <script src="{{ asset('assets/js/plugins/select2.min.js') }}"></script>
    {{-- P01-OWN-12 / owner decision D10: "prevent crossing into another merchant's or the
         operator's origin". THE STORE IS THE PAGE'S, NOT THE VIEWER'S. `getCurrentStore()` reads
         `current_store` off the DEFAULT (`web`) guard, and storefront routes are inside the `web`
         group with the session cookie path `/` -- so any merchant, staff member or operator with a
         panel session is a populated web-guard principal on EVERY storefront request, including
         other merchants'. MEASURED on all three themes before this change: merchant A browsing
         store B's storefront ran STORE A's custom CSS and store B's not at all, and so did the
         operator with a merchant's store selected. `$store` is the store the controller resolved
         from the route slug and is already dereferenced above for the PWA manifest.
         `StorefrontSeoMetaPerStoreTest` records the identical trap being avoided the identical way
         for the SEO meta tags. --}}
    @php
    $admin_css = \App\Models\Utility::GetValueByName('storecss', $store->id);
@endphp
@if(!empty($admin_css))
    <style>
        {!! $admin_css !!}
    </style>
@endif
</head>

<body>
    {{-- GAP-095. FIRST IN THE BODY, so Tab reaches it before the header. WCAG 2.4.1. --}}
    @include('front_end.partials.skip-link')
<div class="overlay" id="filter-overlay"></div>
   @include('front_end.partison.announcement')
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
    {{-- P01-OWN-12 / owner decision D10: "prevent crossing into another merchant's or the
         operator's origin". THE STORE IS THE PAGE'S, NOT THE VIEWER'S. `getCurrentStore()` reads
         `current_store` off the DEFAULT (`web`) guard, and storefront routes are inside the `web`
         group with the session cookie path `/` -- so any merchant, staff member or operator with a
         panel session is a populated web-guard principal on EVERY storefront request, including
         other merchants'. MEASURED on all three themes before this change: merchant A browsing
         store B's storefront ran STORE A's custom JS and store B's not at all, and so did the
         operator with a merchant's store selected. `$store` is the store the controller resolved
         from the route slug and is already dereferenced above for the PWA manifest.
         `StorefrontSeoMetaPerStoreTest` records the identical trap being avoided the identical way
         for the SEO meta tags. --}}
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