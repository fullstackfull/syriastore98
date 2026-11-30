{{--
    PHASE 06 SUPPORT-004 / J30 -- «بموافقة التاجر»: THE MERCHANT'S SUPPORT-ACCESS CONTROL, FROM THE
    HEADER.

    WHY THIS FILE EXISTS, and it is not a design preference. `routes/web.php` registers
    `support-access.index` onto `SupportAccessConsentController@index` and NO FILE IN THE
    APPLICATION NAMED IT: a grep of `app/Listeners/` and `resources/views/superadmin/` for
    `support-access` returned zero, so the only way to open the screen was to type its uri.
    `DeliveredScreenReachabilityTest` failed one case naming exactly that controller, on the
    integration base, and it quotes the owner's standard: *"Backend code, an unreachable screen, or
    a passing isolated test is not complete product delivery."*

    THIS IS THE THIRD INSTANCE OF ONE SHAPE HERE, which is why it is fixed rather than declared.
    `merchant.announcements` (SUPPORT-002) had handler, view, feed service and passing tests and no
    way in; "the KYC shape" was the same feature naming only itself. Both were closed with a real
    entry point and NOT with an allowance, and this follows `x-ss.announcements-link` -- its sibling
    two lines above in the header -- rather than inventing a third pattern.

    ---------------------------------------------------------------------------------------------
     IT BELONGS IN THE MERCHANT CHROME, AND THAT IS READ OFF THE HANDLER RATHER THAN CHOSEN
    ---------------------------------------------------------------------------------------------

    Putting a merchant's consent control in the operator's sidebar would be the wrong half of the
    product, so the answer comes from the predicate the screen itself enforces.
    `SupportAccessConsent::permits()` admits ONLY a merchant who is the root of their own tenant --
    `UserPolicy::merchantTenantRoot($user) === $user->id` -- and the controller states the reason
    the operator is refused in one line that settles the chrome question: *"an operator who could
    consent would be self-authorising, which is the state this requirement exists to end."* A staff
    member of the tenant is refused too (the narrow reading of SUPPORT-004 §5b, and the reversible
    one), and a merchant who has demoted their own `type` resolves no tenant at all.

    SO THE GATE IS THE SCREEN'S OWN PREDICATE, NOT A FRESH ONE. That is the one difference from the
    announcements link, which needs no gate because its screen admits every merchant principal.
    Here a staff member who saw this control would get a 403 from it, so the link and the screen are
    keyed on ONE function and a change to who may consent moves both in the same commit.

    `Auth::guard('web')` EXPLICITLY, never `auth()->user()`, for the reason the controller gives:
    the default guard is what `CustomAuth` can leave set to `customers` or `deliveryboy`, and
    `permits()` refuses a non-`User` principal -- but reading the right guard is what makes the
    refusal about the right person rather than about a null.

    ENFORCEMENT IS NOT TOUCHED. `config('support_access.enforce')` is not read here and stays
    `false`. Wiring a screen into the chrome is not a decision about whether support access is
    refused at the door, which is `J30`'s remaining question and the owner's.

    ---------------------------------------------------------------------------------------------
     THE CONVENTIONS ARE ITS SIBLING'S, DELIBERATELY
    ---------------------------------------------------------------------------------------------

      - A LINK, NOT A DROPDOWN. The notification bell above records the decision in full: a
        dropdown would be a second surface showing the same rows with its own focus trap, its own
        RTL placement and its own dark-mode contrast to verify. One surface, checked once.
      - `aria-label` ALONGSIDE `title`, because `title` alone is not a reliable accessible name
        here -- the Store Link control in the same partial carries the measurement.
      - NO DIRECTION PINNED: no `ml-`/`mr-`/`ps-`/`pe-`. The header mirrors as a whole for an
        Arabic principal and this mirrors with it.
      - `li.dash-h-item` + `a.dash-head-link h-100`, the header's own item shape, so the control
        inherits the chrome's colours in both themes instead of declaring its own -- which is what
        keeps it out of the dark-mode contrast problem rather than passing it.

    ONE NEW KEY PAIR, AND ONLY ONE. `Support access` is ALREADY in both `en.json` and `ar.json`
    (`وصول الدعم`) -- checked, not assumed -- and it is the same noun the consent screen's own
    heading uses, so the merchant reads one word for one thing. The accessible name is longer than
    the tooltip on purpose (a screen reader announces it out of context) and is the new pair.

    THE ICON IS `ti ti-shield-lock` and `aria-hidden`, because the icon is decoration: the
    accessible name is the `aria-label`, and an icon font announced by name reads as its glyph.
--}}

@php
    /*
     * RESOLVED IN THE COMPONENT, NOT IN THE PARTIAL. The header is shared by every panel
     * principal, so the partial gains one line and the question "who may see this" lives with the
     * reason for the answer.
     */
    $supportAccessPrincipal = \Illuminate\Support\Facades\Auth::guard('web')->user();
@endphp

@if (\App\Support\SupportAccess\SupportAccessConsent::permits($supportAccessPrincipal))
    <li class="dash-h-item">
        <a href="{{ route('support-access.index') }}"
           class="dash-head-link h-100"
           data-bs-toggle="tooltip"
           title="{{ __('Support access') }}"
           aria-label="{{ __('Support access to your store') }}">
            <i class="ti ti-shield-lock" aria-hidden="true"></i>
        </a>
    </li>
@endif
