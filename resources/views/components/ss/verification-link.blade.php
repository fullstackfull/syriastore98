{{--
    KYC-001 / KYC-002, GAP-379 -- THE MERCHANT'S OWN VERIFICATION SCREEN, FROM THE HEADER.

    WHY THIS FILE EXISTS, AND WHY IT COULD NOT BE WRITTEN UNTIL NOW. `GET verification`
    (`kyc.index`) was named by two files, `kyc/queue.blade.php` and `kyc/access-log.blade.php`, both
    INSIDE the KYC feature -- the shape `DeliveredScreenReachabilityTest` calls self-contained and
    its own comment calls "the KYC shape". `NAV-004` paid the OPERATOR half of that debt in
    November (`kyc.queue` is in the sidebar and the dashboard panel) and the merchant half stayed
    open on purpose, recorded as `GAP-379`, whose disposition read *"DO NOT ADD A MERCHANT NAV ENTRY
    YET"* for one stated reason: `config('kyc.document_kinds')` shipped EMPTY, so every upload was
    refused, and a link would advertise a feature nobody could use. The same row names its own
    release condition -- *"both halves resolve the moment `J31` is answered"*.

    `J31` WAS ANSWERED ON 2026-11-30 ("Store Syria cells only, for now") AND THE REASON LAPSED WITH
    IT. `config/kyc.php` now carries nine document kinds across the two `store_syria` cells, so a
    merchant can really upload a national id, a passport or a commercial registration and really
    submit the record for review; the four other cells stay deliberately `[]`, which is the other
    half of the same answer. The controller's own docblock had already been corrected -- *"(Read
    'ships EMPTY' until 2026-12-06; the config was filled a week earlier.)"* -- while the register
    row and the census comment that both rest on the emptiness were not. A reason that has lapsed
    reads exactly like a reason that holds.

    -----------------------------------------------------------------------------------------------
     THE GATE HERE IS THE HANDLER'S OWN PAIR OF CALLS, ASKED AGAIN -- NOT A SECOND COPY OF THE RULE
    -----------------------------------------------------------------------------------------------

    `KycVerificationController::index()` resolves `KycAccess::ownStore()` from the principal and then
    asks `KycAccess::permitsOwnDocuments()`, refusing 403 when either answers no. This asks THE SAME
    TWO CALLS IN THE SAME ORDER, rather than restating the rule as `type === 'admin'` or as the
    permission name, and that matters in both directions:

      1. IT CANNOT DRIFT. The merchant limb of that gate is OWNERSHIP (`stores.created_by`) and the
         staff limb is `MerchantPermissions::allows()` with a permission that is deliberately NOT
         seeded. A link gated on the permission alone would be invisible to the tenant root -- the
         one person the screen is for -- and a link gated on "is signed in" would be offered to
         staff the handler refuses. Asking the handler's own calls gets both right by construction.
      2. THIS IS NOT THE SECURITY CONTROL. The handler's `abort(403)` is, and it is untouched here.
         Hiding a link is a courtesy; it is never a gate.

    `Auth::guard('web')` EXPLICITLY, never `auth()->user()`: the default guard is what `CustomAuth`
    can leave set to `customers` or `deliveryboy`, so `auth()->user()` answers for the wrong
    principal in exactly that case -- and `ownStore()` would then resolve a store for somebody this
    screen is not about. And NOT `auth('web')->check()` as the condition: registration is open and a
    visitor holds both the `web` and `customers` sessions, so "signed in" is not a role (P1-SEC-73).

    THE OPERATOR IS DELIBERATELY NOT OFFERED THIS. `ownStore()` answers null for a platform
    principal by design -- it is the helper that exists so the operator does not get the fabricated
    store 1 that `getCurrentStore()` would hand them -- so the condition is false for them and the
    handler would refuse them 403 anyway. Their screen is `kyc.queue`, which their own sidebar names.

    -----------------------------------------------------------------------------------------------
     CONVENTIONS ARE ITS SIBLINGS', DELIBERATELY
    -----------------------------------------------------------------------------------------------

    `x-ss.support-access-link`, `x-ss.announcements-link` and `x-ss.contextual-help-link` sit beside
    this in the header; this follows them rather than inventing a second shape for the same control:

      - A LINK, NOT A DROPDOWN. One surface, checked once in all four combinations.
      - `aria-label` ALONGSIDE `title`, because `title` alone is not a reliable accessible name here
        -- the Store Link control in the same partial records that measurement.
      - NO DIRECTION PINNED: no `ml-`/`mr-`/`ps-`/`pe-`. The header mirrors as a whole for an Arabic
        principal and this mirrors with it.
      - `li.dash-h-item` + `a.dash-head-link h-100`, the header's own item shape.

    TRANSLATION. `Verification` is already in BOTH `en.json` and `ar.json` -- checked, not assumed --
    and is the noun the merchant's own screen and its breadcrumb use, so the control and the screen
    it opens read the same word. The longer `aria-label` key is new and was added to both files in
    the same change; `TranslationFileIntegrityTest` fails on a one-sided key.

    ICON. `ti-certificate` is present in the shipped `public/assets/fonts/tabler-icons.min.css` --
    verified by grep rather than taken from Tabler's documentation, which lists glyphs this build
    does not ship -- and it is the glyph the operator's own `Verification queue` entry uses, so the
    two halves of one feature are not drawn with two different symbols.
--}}

@php
    $ssKycPrincipal = \Illuminate\Support\Facades\Auth::guard('web')->user();
    $ssKycOwnStore = \App\Services\Kyc\KycAccess::ownStore($ssKycPrincipal);
@endphp

@if ($ssKycOwnStore !== null && \App\Services\Kyc\KycAccess::permitsOwnDocuments($ssKycPrincipal, $ssKycOwnStore))
    <li class="dash-h-item">
        <a href="{{ route('kyc.index') }}"
           class="dash-head-link h-100"
           data-bs-toggle="tooltip"
           title="{{ __('Verification') }}"
           aria-label="{{ __('Verification documents for your store') }}">
            <i class="ti ti-certificate" aria-hidden="true"></i>
        </a>
    </li>
@endif
