#!/usr/bin/env python3
"""
MUTATION PROOF FOR `MKT-005` / `GAP-191` — the membership tier, end to end.

Run from the repository root:
  python3 tests/Support/bin/mutate-mkt005-membership-tier.py

This is this project's stricter TDD rule made repeatable for the tier slice: after the fix, revert
it and confirm the test fails again. The slice's whole value is a set of ABSENCES -- an unpublished
tier is absent, another store's tier is absent, the internal segment name is absent -- and an
absence is the easiest thing in this repository to assert for the wrong reason, because an empty
render satisfies every `assertDontSee` ever written. Each entry below removes one guard and names
the single case that must notice.

M3 IS THE OWNER'S RULING AND THE REASON THE ROSTER EXISTS. The ruling is that a shopper-facing
surface must not disclose customer-segment definitions. The plausible-looking regression is not
malice, it is helpfulness: a later change makes `publicPayload()` fall back to `name` so that a
merchant who forgot the public name still "sees something", and the page then prints `Whales` or
`High refund rate` to the person it describes. M3 is that exact edit, and the disclosure case is
the only thing in the suite that notices.

M9 IS DECLARED `survives`, ON PURPOSE AND WITH THE ARGUMENT WRITTEN DOWN. `ProgrammeTier::holds()`
re-states the store predicate that `publishedFor()` and `CustomerSegment::customers()` already
apply, so removing it changes no behaviour the suite can reach -- it is the belt to that brace, kept
because `customers()` is a vendored-adjacent query whose scope this slice does not own. `mutate.py`
records why this must be DECLARED rather than left to sit among the survivors: an expected survivor
and a real one in the same list is how five stale anchors went unnoticed in another roster.

M4 IS THE ONE THAT WOULD READ AS A FEATURE. Taking the store from `{storeSlug}` instead of from the
shopper's own row looks like "respect the URL the shopper is on" and is CLAUDE.md's most productive
defect class in this codebase: a tenant predicate built from caller-supplied input is not a tenant
check. The case it reds drives store B's slug with store A's shopper.
"""

from __future__ import annotations

import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))

from mutate import Mutation, run  # noqa: E402

TIER = 'app/Support/Segments/ProgrammeTier.php'
VIEW = 'resources/views/marketing/membership.blade.php'
TAB = 'resources/views/front_end/common/account-tab.blade.php'
CONTROLLER = 'app/Http/Controllers/CustomerSegmentController.php'
TEST = 'tests/Feature/Marketing/MembershipTierJourneyTest.php'

MUTATIONS = [
    Mutation(
        name='MKT005/M1 nothing is private: the published filter is dropped (the revert)',
        path=TIER,
        old="            ->where('tier_published', true)\n",
        new="",
        test_file=TEST,
        filter='test_an_unpublished_tier_the_shopper_matches_is_not_shown',
    ),
    Mutation(
        name='MKT005/M2 a published row with no public name becomes a tier',
        path=TIER,
        old="            ->whereNotNull('tier_public_name')\n            ->where('tier_public_name', '!=', '')\n",
        new="",
        test_file=TEST,
        filter='test_a_published_row_with_no_shopper_facing_name_shows_nothing',
    ),
    Mutation(
        name='MKT005/M3 the internal segment name is published to the shopper',
        path=TIER,
        old="            'name' => (string) $segment->tier_public_name,",
        new="            'name' => (string) ($segment->tier_public_name ?: $segment->name),",
        test_file=TEST,
        # NOT the page-level disclosure case: it SURVIVED this mutation, because `publishedFor()`
        # already refuses a row with no public name and the fallback is unreachable through the page.
        # The ruling is a property of `publicPayload()` and is asked of it directly.
        filter='test_the_public_payload_never_falls_back_to_the_internal_name',
    ),
    Mutation(
        name='MKT005/M4 the store is taken from the slug instead of the shopper',
        path=TIER,
        old="        $storeId = (int) $customer->store_id;",
        new="        $storeId = (int) \\App\\Models\\Store::where('slug', request()->route('storeSlug'))->value('id');",
        test_file=TEST,
        filter='test_the_store_comes_from_the_shopper_and_not_from_the_slug',
    ),
    Mutation(
        name='MKT005/M5 the ladder is inverted so the lowest tier wins',
        path=TIER,
        old="            ->orderByDesc('tier_rank')",
        new="            ->orderBy('tier_rank')",
        test_file=TEST,
        filter='test_the_highest_ranked_tier_wins_when_a_shopper_matches_several',
    ),
    Mutation(
        name='MKT005/M6 the empty state is written in English instead of through __()',
        path=VIEW,
        old="<p>{{ __('You are not in a membership tier at the moment.') }}</p>",
        new="<p>You are not in a membership tier at the moment.</p>",
        test_file=TEST,
        filter='test_the_arabic_empty_state_is_translated',
    ),
    Mutation(
        name='MKT005/M7 the link is offered by a shop that publishes no tier',
        path=TAB,
        old="                && \\App\\Support\\Segments\\ProgrammeTier::storeHasPublishedTiers((int) auth('customers')->user()->store_id))",
        new="                && true)",
        test_file=TEST,
        filter='test_a_store_that_publishes_no_tier_offers_no_membership_link',
    ),
    Mutation(
        name='MKT005/M8 publishing with no shopper-facing name is accepted',
        path=CONTROLLER,
        old="            'tier_public_name' => 'nullable|string|max:60|required_if:tier_published,1,true,on',",
        new="            'tier_public_name' => 'nullable|string|max:60',",
        test_file=TEST,
        filter='test_publishing_without_a_shopper_facing_name_is_refused_with_its_reason',
    ),
    Mutation(
        name="MKT005/M9 holds() stops re-stating the store predicate (equivalent by design)",
        path=TIER,
        old="        if ((int) $segment->store_id !== (int) $customer->store_id) {\n            return false;\n        }\n\n",
        new="",
        test_file=TEST,
        filter='test_another_stores_published_tier_is_never_the_shoppers',
        expected='survives',
    ),
]

if __name__ == '__main__':
    sys.exit(run(MUTATIONS))
