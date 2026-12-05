{{--
    PHASE 06 SUPPORT-002 -- «إعلانات المنصة»: WHAT THE PLATFORM TELLS ITS MERCHANTS, FROM THE HEADER.

    WHY THIS FILE EXISTS AT ALL, and it is not a design preference. The consolidated gates on
    2026-11-29 -- owed since four workstream branches were merged without them -- reported
    `merchant.announcements` as a DELIVERED SCREEN THAT NO FILE IN THE APPLICATION NAMED. The
    handler, the view, the feed service and their tests were all written and all passing, and the
    only way to open the screen was to type its uri. `DeliveredScreenReachabilityTest` names the
    owner's standard for exactly this: *"Backend code, an unreachable screen, or a passing isolated
    test is not complete product delivery."* It also reported the feature as self-contained -- every
    screen of it named only from inside itself -- which it calls "the KYC shape".

    So this is the entry point, and it is the LAST missing piece of SUPPORT-002's Laravel half
    rather than an addition to it.

    THE CONVENTIONS HERE ARE ITS SIBLING'S, DELIBERATELY. `x-ss.contextual-help-link` is the other
    half of SUPPORT-002 and sits next to this in the header; everything below follows it rather than
    inventing a second shape for the same kind of control:

      - A LINK, NOT A DROPDOWN. The notification bell above both of these records the decision in
        full: a dropdown would be a second surface showing the same rows with its own focus trap,
        its own RTL placement and its own dark-mode contrast to verify. One surface, checked once.
      - `aria-label` ALONGSIDE `title`, because `title` alone is not a reliable accessible name
        here -- the Store Link control in the same partial records the measurement.
      - NO DIRECTION PINNED: no `ml-`/`mr-`/`ps-`/`pe-`. The header mirrors as a whole for an Arabic
        principal and this mirrors with it.
      - `li.dash-h-item` + `a.dash-head-link h-100`, the header's own item shape.

    NO NEW TRANSLATION KEY. `Announcements` and `Announcements from Store Syria` are already in
    BOTH `en.json` and `ar.json` -- checked, not assumed, because `ArabicUiCoverageTest` scans this
    partial's siblings for `__()` keys absent from `ar.json` and a new English-only key would fail
    it. Reusing the operator screens' own wording also means the merchant and the operator read the
    same noun for the same thing.

    NO GATE, AND THAT IS THE HANDLER'S JOB RATHER THAN THIS FILE'S. The announcement table has no
    `store_id`: an announcement is the platform's and reaches every tenant, which
    `MerchantAnnouncementFeedTest` asserts by failing if that column ever appears.
    `MerchantAnnouncementController::index()` checks `instanceof User` itself and redirects a
    non-merchant to the login screen, because CLAUDE.md records twice that a handler-level check
    behind an `abort()`ing middleware is invisible to an HTTP test. This control is rendered inside
    the authenticated panel chrome, so there is no second gate to add here -- and adding one keyed
    on `auth('web')->check()` would be the P1-SEC-73 mistake, since registration is open and a
    visitor can hold both the `web` and `customers` sessions.
--}}

<li class="dash-h-item">
    <a href="{{ route('merchant.announcements') }}"
       class="dash-head-link h-100"
       data-bs-toggle="tooltip"
       title="{{ __('Announcements') }}"
       aria-label="{{ __('Announcements from Store Syria') }}">
        <i class="ti ti-speakerphone" aria-hidden="true"></i>
    </a>
</li>
