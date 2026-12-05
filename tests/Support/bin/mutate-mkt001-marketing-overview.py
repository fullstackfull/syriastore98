#!/usr/bin/env python3
"""
MUTATION PROOF for `MKT-001` (b) and (c) — the marketing overview, and the link back from analytics.

THE SLICE IS MOSTLY GATE AND MOSTLY VIEW, which is the combination this project has the worst record
with: a refusal is a 302 to the dashboard (HTTP 200 on arrival, which a status assertion photographs
as the screen), a hidden tile is indistinguishable from an entitlement decision, and a Blade change
can be served from a stale compiled view after a revert. So each half is reverted separately and the
harness restores mtimes and clears the view cache for every `.blade.php` mutation.

WHAT EACH MUTATION IS FOR
-------------------------

  1-2. THE REFUSAL. Deleting the gate must be CAUGHT, and so must inverting the two REASONS: the
       project's rule is that a refusal assertion keyed on the status alone cannot tell a gate from
       a missing row, so the swap proves the cases read the reason and not the redirect.

  3.   THE FILTER. `visibleFor()` returning everything is the usability-and-disclosure defect the
       controller's comment argues against, and it is invisible to any test that only asserts a
       tile is PRESENT.

  4.   THE EMPTY STATE. Without it a delegated staff member sees an empty grid, which reads as "this
       store has no marketing tools" — a different and false claim.

  5-6. DIRECTION (b). Removing the include, and widening the partial's gate to the SCREEN's own
       predicate (`ReportAccess`, which carries a tenant-owner pass the marketing predicate
       deliberately does not), are the two ways this link breaks: no link at all, and a link to a
       refusal. The second is the one `_analytics_link`'s docblock was written about, and only the
       negative case catches it.

  7.   THE OPERATOR LIMB. Removing it is the lockout CLAUDE.md calls the serious error. Note that
       the mutation is in the SHARED service, so it is reverted rather than edited: this slice does
       not own that file, and the mutation proves the overview's case measures the limb.

  8-9. THE REGISTRY PARITY. A route and a permission that disagree with `CompanyMenuListener` are
       the two silent ways the second list rots — the permission one being the dangerous direction,
       per that listener's own note written after `P1-SEC-09`.

  10.  THE TRANSLATION. An English string with no `ar.json` key renders as English inside an RTL
       page, which an Arabic smoke test reads straight past.

  11.  THE DIRECTION TOKEN. A physical `mr-*` in place of the logical `me-*` survives an Arabic
       render and lays out backwards for a real reader.
"""

import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, main  # noqa: E402

SCREEN = 'tests/Feature/Marketing/MarketingOverviewScreenTest.php'
REGISTRY = 'tests/Unit/Marketing/MarketingSectionRegistryTest.php'

CONTROLLER = 'app/Http/Controllers/MarketingOverviewController.php'
SECTION = 'app/Support/Marketing/MarketingSection.php'
ACCESS = 'app/Services/MarketingScreenAccess.php'
OVERVIEW_VIEW = 'resources/views/marketing/overview.blade.php'
LINK_VIEW = 'resources/views/marketing/_marketing_link.blade.php'
ANALYTICS_VIEW = 'resources/views/analytics/index.blade.php'
MENU = 'app/Listeners/CompanyMenuListener.php'
ARABIC = 'resources/lang/ar.json'

MUTATIONS = [
    # ---- 1-2. the refusal, and the two reasons -------------------------------------------------
    Mutation(
        name='the overview gate is deleted (any signed-in visitor reads the section)',
        path=CONTROLLER,
        old="        if ($refusal = MarketingSection::permitsOverview($user)) {\n"
            "            return redirect()->route('dashboard')->with('error', __($refusal));\n"
            "        }\n",
        new='',
        test_file=SCREEN,
        filter='test_a_merchant_without_the_section_permission_is_refused_with_a_reason',
    ),
    Mutation(
        name='the two refusal REASONS are swapped (same 302, opposite facts)',
        path=ACCESS,
        old="    public const DENIED = 'Permission denied.';",
        new="    public const DENIED = 'No store is selected.';",
        test_file=SCREEN,
        filter='test_a_merchant_without_the_section_permission_is_refused_with_a_reason',
    ),

    # ---- 3-4. what the page shows --------------------------------------------------------------
    Mutation(
        name='visibleFor() stops filtering (seven links to refusals, and a capability disclosure)',
        path=SECTION,
        old='        return array_values(array_filter(\n'
            '            self::CAPABILITIES,\n'
            '            static fn (array $capability): bool => self::permits($user, $capability)\n'
            '        ));',
        new='        return self::CAPABILITIES;',
        test_file=SCREEN,
        filter='test_only_the_capabilities_this_principal_may_open_are_listed',
    ),
    Mutation(
        name='the empty state is replaced by an empty grid ("this store has no marketing tools")',
        path=OVERVIEW_VIEW,
        old="<h2 class=\"ss-empty__title\">{{ __('No marketing tools are available to you') }}</h2>",
        new='<h2 class="ss-empty__title"></h2>',
        test_file=SCREEN,
        filter='test_a_principal_entitled_to_the_section_and_nothing_in_it_is_told_so',
    ),

    # ---- 5-6. direction (b) --------------------------------------------------------------------
    Mutation(
        name='the analytics screen stops including the marketing link (direction (b) reverted)',
        path=ANALYTICS_VIEW,
        old="@include('marketing._marketing_link')",
        new='',
        test_file=SCREEN,
        filter='test_the_analytics_screen_links_back_to_marketing',
    ),
    Mutation(
        name='the overview stops including the FORWARD link (direction (a) lost on the new page)',
        path=OVERVIEW_VIEW,
        old="@include('marketing._analytics_link')",
        new='',
        test_file=SCREEN,
        filter='test_the_overview_links_forward_to_analytics',
    ),
    Mutation(
        name="the link's gate becomes the SCREEN's own predicate (a link to a refusal)",
        path=LINK_VIEW,
        old="@if (\\App\\Support\\Marketing\\MarketingSection::permitsOverview(auth('web')->user()) === null)",
        new="@if (\\App\\Services\\ReportAccess::permits(auth('web')->user(), \\App\\Services\\ReportAccess::REPORTS))",
        test_file=SCREEN,
        filter='test_the_link_is_absent_for_a_principal_the_overview_would_refuse',
    ),

    # ---- 7. the operator limb ------------------------------------------------------------------
    Mutation(
        name='the operator limb is removed from the shared predicate (a lockout, not a tightening)',
        path=ACCESS,
        old='        if (! $isOperator && ! $user->isAbleTo($permission)) {',
        new='        if (! $user->isAbleTo($permission)) {',
        test_file=SCREEN,
        filter='test_the_platform_operator_is_admitted_by_the_predicate_rather_than_locked_out',
    ),

    # ---- 8-9. the registry parity --------------------------------------------------------------
    Mutation(
        name='a tile names a route the sidebar does not (the second list rots silently)',
        path=SECTION,
        old="            'route' => 'newsletter.index',",
        new="            'route' => 'coupon.index',",
        test_file=REGISTRY,
        filter='test_every_tile_agrees_with_the_sidebar_registry',
    ),
    Mutation(
        name='a tile gates on a DIFFERENT permission than the sidebar (the dangerous direction)',
        path=MENU,
        old="            'route' => 'wishlist.index',\n"
            "            'module' => $module,\n"
            "            'permission' => 'Manage Wishlist'",
        new="            'route' => 'wishlist.index',\n"
            "            'module' => $module,\n"
            "            'permission' => 'Manage Cart'",
        test_file=REGISTRY,
        filter='test_every_tile_agrees_with_the_sidebar_registry',
    ),

    # ---- 10-11. bilingual ----------------------------------------------------------------------
    Mutation(
        name='a tile description loses its Arabic key (English inside an RTL page)',
        path=ARABIC,
        old='"Discount codes a shopper types at checkout.": "رموز خصم يكتبها المتسوّق عند إتمام الشراء."',
        new='"Discount codes a shopper types at checkout.XX": "رموز خصم يكتبها المتسوّق عند إتمام الشراء."',
        test_file=REGISTRY,
        filter='test_every_tile_carries_the_keys_the_view_renders',
    ),
    Mutation(
        name='the tile icon spacing becomes a PHYSICAL margin (lays out backwards in Arabic)',
        path=OVERVIEW_VIEW,
        old='<i class="ti ti-{{ $capability[\'icon\'] }} me-2" aria-hidden="true"></i>',
        new='<i class="ti ti-{{ $capability[\'icon\'] }} mr-2" aria-hidden="true"></i>',
        test_file=SCREEN,
        filter='test_neither_new_view_hard_codes_a_direction',
    ),
]

if __name__ == '__main__':
    # `main`, not `run`, so `--check` works: it asks whether every anchor and filter is
    # still live without running anything. A roster that calls `run` directly turns
    # `--check` into a full execution, which is how a dead anchor in
    # `mutate-j37-referral-rewards.py` survived this lane's own GAP-962 edit.
    sys.exit(main(MUTATIONS))
