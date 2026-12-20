@php
    /* P2.5-WAVE-4 (shell hygiene): this footer, on the SUPER-ADMIN layout (main.blade.php), shipped
       the vendored WorkDo demo copyright line (a frozen year and a demo author) and four inert
       navigation links that led nowhere. It now renders the one brand, mirroring
       footerlink.blade.php and guest.blade.php: the operator's own footer_text setting when set,
       else platform.brand_name. D-40 settled that there is one brand across web and Flutter. */
    $ssFooterText = getSuperAdminAllSetting()['footer_text'] ?? null;
@endphp
<footer class="dash-footer">
    <div class="footer-wrapper">
      <div class="py-1">
        <span class="text-muted">@if (empty($ssFooterText) || (strpos($ssFooterText, '©') === false && strpos($ssFooterText, '&copy;') === false))&copy; @endif{{ date('Y') }} {{ $ssFooterText ?? config('platform.brand_name') }}</span>
      </div>
    </div>
  </footer>

{{-- P2-01-11: sidebar behaviour for layouts/main.blade.php, which includes
     this footer and partision.sidebar but neither dash.js nor
     partision.footerlink.

     Without it the workspace chip's switcher renders as a button whose listbox
     nothing ever un-hides — a control that does nothing — on the nine
     super-admin screens that extend that layout.

     The rail toggle is inert on those screens either way, since no host script
     there owns #vertical-nav-toggle; this file only persists and labels a
     state it does not set, so it degrades to a no-op rather than misbehaving. --}}
<script src="{{ asset('js/store-syria-nav.js') }}?v={{ \App\Support\DesignSystemAssets::version('js/store-syria-nav.js') }}"></script>
