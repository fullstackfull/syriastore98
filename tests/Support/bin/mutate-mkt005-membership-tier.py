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

M10 IS THE REGRESSION THIS SLICE ACTUALLY SHIPPED AND THEN FIXED, so it is the entry most likely to
matter later. `store()` is an UPSERT and the create form's tier inputs are always blank, so writing
those columns on the existing-segment path un-published a tier whenever a merchant re-saved the
segment's RULE -- with a `Segment updated.` flash and nothing to say a storefront label had just been
taken down. The mutation puts that back.

AND M8's ANCHOR DIED THE MOMENT `updateTier()` WAS WRITTEN, which is this harness's own fifth lesson
arriving inside the slice that added the harness. The tier endpoint states the same four validation
rules -- that is the point of it -- so the rule line stopped being unique and `check()` answered
"anchor appears 2 times ... this mutation proves NOTHING" before a single test ran. It was re-pointed
so that it quotes the tail that separates the two doors -- `store()` refuses back to the INDEX, the
tier form back to the segment's own page -- which makes M8 and M11 the SAME mutation at each of the
two doors that can publish a tier. The first re-point did something worse than dying: it moved to the
segment `kind` rule, where the anchor was live and the mutation SURVIVED, because no case in this
file's own test drives that claim. A live anchor on a claim the named test does not cover is the same
lie one step further on, and only running the roster shows it.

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
        name='MKT005/M8 the create form accepts publication with no shopper-facing name',
        path=CONTROLLER,
        # THE ANCHOR RUNS TO THE REDIRECT BECAUSE THE RULE LINE ALONE IS NO LONGER UNIQUE:
        # `updateTier()` states the same four rules, which is the point of it, and `check()` answered
        # "anchor appears 2 times -- this mutation proves NOTHING" the moment it was written. The
        # tail is what separates the two doors: this one refuses back to the INDEX, the tier form
        # back to the segment's own page, so M8 and M11 are the same mutation at the two doors that
        # can publish a tier. A first re-point moved it to the `kind` rule instead and SURVIVED --
        # a live anchor on a claim this file's own test does not drive, which is the same lie one
        # step further on.
        old=(
            "            'tier_public_name' => 'nullable|string|max:60|required_if:tier_published,1,true,on',\n"
            "            'tier_benefit' => 'nullable|string|max:255',\n"
            "            'tier_rank' => 'nullable|integer|min:0|max:65535',\n"
            "        ], [\n"
            "            'tier_public_name.required_if' => __('A tier shoppers can see needs a name written for them.'),\n"
            "        ]);\n"
            "\n"
            "        if ($validator->fails()) {\n"
            "            return redirect()->route('customer-segments.index')"
        ),
        new=(
            "            'tier_public_name' => 'nullable|string|max:60',\n"
            "            'tier_benefit' => 'nullable|string|max:255',\n"
            "            'tier_rank' => 'nullable|integer|min:0|max:65535',\n"
            "        ], [\n"
            "            'tier_public_name.required_if' => __('A tier shoppers can see needs a name written for them.'),\n"
            "        ]);\n"
            "\n"
            "        if ($validator->fails()) {\n"
            "            return redirect()->route('customer-segments.index')"
        ),
        test_file=TEST,
        filter='test_publishing_without_a_shopper_facing_name_is_refused_with_its_reason',
    ),
    Mutation(
        name='MKT005/M10 the create form writes the tier on the upsert path too (the regression)',
        path=CONTROLLER,
        old="        if (! $segment->exists) {\n            $segment->tier_published = $request->boolean('tier_published');",
        new="        if (true) {\n            $segment->tier_published = $request->boolean('tier_published');",
        test_file=TEST,
        filter='test_re_saving_a_segments_rule_does_not_silently_unpublish_its_tier',
    ),
    Mutation(
        name='MKT005/M11 publishing from the segment page stops requiring a shopper-facing name',
        path=CONTROLLER,
        old="            'tier_public_name' => 'nullable|string|max:60|required_if:tier_published,1,true,on',\n            'tier_benefit' => 'nullable|string|max:255',\n            'tier_rank' => 'nullable|integer|min:0|max:65535',\n        ], [\n            'tier_public_name.required_if' => __('A tier shoppers can see needs a name written for them.'),\n        ]);\n\n        if ($validator->fails()) {\n            return redirect()->route('customer-segments.show', $segment->id)",
        new="            'tier_public_name' => 'nullable|string|max:60',\n            'tier_benefit' => 'nullable|string|max:255',\n            'tier_rank' => 'nullable|integer|min:0|max:65535',\n        ], [\n            'tier_public_name.required_if' => __('A tier shoppers can see needs a name written for them.'),\n        ]);\n\n        if ($validator->fails()) {\n            return redirect()->route('customer-segments.show', $segment->id)",
        test_file=TEST,
        filter='test_publishing_from_the_segment_page_without_a_name_is_refused_with_its_reason',
    ),
    Mutation(
        name='MKT005/M12 the tier form stops carrying the stored wording back to the merchant',
        path='resources/views/customer_segments/show.blade.php',
        old="value=\"{{ old('tier_public_name', $segment->tier_public_name) }}\">",
        new="value=\"{{ old('tier_public_name') }}\">",
        test_file=TEST,
        filter='test_the_segment_page_prefills_the_tier_form_with_what_is_published',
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
