{{--
    `MKT-001` (b) — THE REVERSE DIRECTION. «قسم تسويق مستقل مرتبط بالتحليلات» is a link BOTH WAYS.

    `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md`'s `MKT-001` row: *"(b) NOT IMPLEMENTED — the REVERSE
    direction. No analytics, report or finance screen links to any marketing screen. Buildable with
    no owner decision: it is the mirror of (a), one shared partial plus an include."* This is that
    partial, and `marketing/_analytics_link.blade.php` is (a).

    THE GATE IS THE DESTINATION'S OWN PREDICATE, which is the whole lesson of (a)'s docblock. There
    it is `ReportAccess::permits()` because the destination is `/analytics`; here the destination is
    `/marketing`, so it is `MarketingSection::permitsOverview()` — which calls
    `MarketingScreenAccess::refusal()`, the same shared predicate five marketing screens already
    use. Asking anything else is the measured trap:

      - `@permission('Manage Marketing')` is `isAbleTo()` ALONE. Laratrust has no super-admin
        bypass, so it would hide this link from the platform OPERATOR, whom the overview admits.
      - `ReportAccess::permits()` — the gate on the screen this partial is INCLUDED in — would be
        the caller's entitlement rather than the destination's, and it carries a tenant-owner pass
        that the marketing predicate deliberately does not (`SavedViewPolicy::OWNER_ADMITTED_SCREENS`
        records that as an owner decision taken the other way). It would show a link to a refusal.

    SO A REFUSED PRINCIPAL IS SHOWN NOTHING, never a link to a refusal — and the question asked here
    is answered by one predicate, so this partial and the overview cannot disagree.

    `null` IS PASSED THROUGH SAFELY: the predicate's own first arm returns `DENIED` for a null user,
    so an unauthenticated render (defence in depth — these screens sit behind `auth`) emits nothing.

    THE WRAPPER IS THE CALLER'S, exactly as in (a), because the screens that include this have
    different action areas. `ss-btn--secondary` and never `--primary`: the design system wants one
    primary action per screen, and two brand-filled buttons side by side means no primary action at
    all.
--}}
@if (\App\Support\Marketing\MarketingSection::permitsOverview(auth('web')->user()) === null)
    <a href="{{ route('marketing.overview') }}" class="ss-btn ss-btn--secondary ss-btn--sm me-1">
        <i class="ti ti-confetti" aria-hidden="true"></i>
        <span>{{ __('Marketing') }}</span>
    </a>
@endif
