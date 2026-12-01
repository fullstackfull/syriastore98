{{--
    PHASE 06 SUPPORT-004 / J30 -- «بموافقة التاجر»: THE MERCHANT'S CONSENT SCREEN, FROM THE HEADER.

    WHY THIS FILE EXISTS, and it is not a design preference. `DeliveredScreenReachabilityTest`
    reported `support-access.index` as a DELIVERED SCREEN THAT NO FILE IN THE APPLICATION NAMED:
    `SupportAccessConsentController`, `resources/views/support_access/consent.blade.php`, the
    consent mechanism and their tests were all written and all passing, and the only way to open the
    screen was to type its uri. The commit that introduced the route is an ancestor of the
    integration base, so this was live and not another workstream's in-flight state.

    THIS IS THE THIRD TIME THIS SHAPE HAS SHIPPED HERE, which is why it is closed with an entry
    point and NOT with an entry in `SELF_CONTAINED_ALLOWANCE`:
      - `merchant.announcements` (SUPPORT-002) -- fixed with `x-ss.announcements-link`, beside this.
      - "the KYC shape" -- every screen of the feature named only from inside the feature itself.
      - this.

    -----------------------------------------------------------------------------------------------
     THE GATE HERE IS THE HANDLER'S OWN PREDICATE, ASKED AGAIN -- NOT A SECOND COPY OF THE RULE
    -----------------------------------------------------------------------------------------------

    `SupportAccessConsentController::index()` answers 403 for anybody `SupportAccessConsent::permits()`
    refuses: the platform operator, a staff member, a demoted merchant. A link rendered for those
    principals would be a control that refuses when used, and it would tell them a screen exists
    that is not theirs.

    So this asks `SupportAccessConsent::permits()` -- THE SAME CALL THE HANDLER MAKES -- rather than
    restating the rule as `type === 'admin'` or anything else that could drift away from it. Two
    things follow, and both matter:

      1. THIS IS NOT THE SECURITY CONTROL. The handler's `abort(403)` is, and it is untouched by
         this file. Hiding a link is a courtesy; it is never a gate. CLAUDE.md records the inverse
         mistake twice (`GAP-307`): a handler check behind an `abort()`ing middleware is invisible to
         an HTTP test, so the refusal must live in the handler and be driven there.
      2. IT CANNOT DRIFT. If `permits()` changes, the link and the gate change together.

    `Auth::guard('web')` EXPLICITLY, never `auth()->user()`: the default guard is what `CustomAuth`
    can leave set to `customers` or `deliveryboy`, and CLAUDE.md records that `auth()->user()`
    answers for the wrong principal in exactly that case. And NOT `auth('web')->check()` as the
    condition -- registration is open and a visitor holds both the `web` and `customers` sessions, so
    "signed in" is not a role (P1-SEC-73).

    -----------------------------------------------------------------------------------------------
     CONVENTIONS ARE ITS SIBLINGS', DELIBERATELY
    -----------------------------------------------------------------------------------------------

    `x-ss.announcements-link` and `x-ss.contextual-help-link` sit next to this in the header; this
    follows them rather than inventing a second shape for the same kind of control:

      - A LINK, NOT A DROPDOWN. A dropdown would be a second surface showing the same rows with its
        own focus trap, RTL placement and dark-mode contrast to verify. One surface, checked once.
      - `aria-label` ALONGSIDE `title`, because `title` alone is not a reliable accessible name here
        -- the Store Link control in the same partial records that measurement.
      - NO DIRECTION PINNED: no `ml-`/`mr-`/`ps-`/`pe-`. The header mirrors as a whole for an Arabic
        principal and this mirrors with it.
      - `li.dash-h-item` + `a.dash-head-link h-100`, the header's own item shape.

    TRANSLATION. `Support access` is already in BOTH `en.json` and `ar.json` -- checked, not assumed
    -- and is the noun the consent screen itself uses, so the control and the screen it opens read
    the same word. The longer `aria-label` key is new and was added to both files in the same change;
    `TranslationFileIntegrityTest` fails on a one-sided key.

    ICON. `ti-shield-lock` is present in the shipped `public/assets/fonts/tabler-icons.min.css`
    -- verified by grep rather than assumed, because the header only uses nine `ti-` glyphs and a
    missing one renders as an empty box with no error.
--}}

@php
    $ssSupportAccessPrincipal = \Illuminate\Support\Facades\Auth::guard('web')->user();
@endphp

@if (\App\Support\SupportAccess\SupportAccessConsent::permits($ssSupportAccessPrincipal))
    <li class="dash-h-item">
        <a href="{{ route('support-access.index') }}"
           class="dash-head-link h-100"
           data-bs-toggle="tooltip"
           title="{{ __('Support access') }}"
           aria-label="{{ __('Support access requests for your store') }}">
            <i class="ti ti-shield-lock" aria-hidden="true"></i>
        </a>
    </li>
@endif
