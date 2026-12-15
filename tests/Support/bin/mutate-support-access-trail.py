#!/usr/bin/env python3
"""
`SUPPORT-004`, THE MERCHANT-VISIBLE AUDIT — DOES THE SUITE NOTICE WHEN THE TRAIL STOPS BEING TRUE?

A trail is a READER, and every claim it makes is either a claim about which rows it chose or a claim
about words. Both are the kind of thing a test can appear to assert while asserting nothing — and
the failure mode here is worse than a blank screen, because a wrong audit trail is read as fact.

  T1  the subject predicate goes, so one merchant reads another's trail.
  T2  an action falls through to the generic sentence, which reads as honest and says nothing.
  T3  the shown-details safe set becomes "whatever is in `new_values`".
  T4  the actor is not named, so the audit says somebody at Store Syria did it.
  T5  the ceiling is ignored, so a cut list never says it was cut.
  T6  a closed vocabulary prints its machine value.
  T7  the empty state renders an empty list, which reads as "support did nothing".
  T8  `USED` rows are filtered out, leaving the lifecycle and hiding the uses -- which is the exact
      state this feature was built to end: a tally with no list behind it.
"""

import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, main  # noqa: E402

TRAIL = 'app/Support/SupportAccess/SupportAccessTrail.php'
VIEW = 'resources/views/support_access/consent.blade.php'
TEST = 'tests/Feature/Support/SupportAccessTrailTest.php'

MUTATIONS = [
    Mutation(
        name='T1 the trail reads every grant rather than this one',
        path=TRAIL,
        old="            ->where('subject_id', (int) $grant->id)",
        new="            ->whereNotNull('subject_id')",
        test_file=TEST,
        filter='test_a_merchant_sees_no_trail_for_another_merchants_grant',
    ),
    Mutation(
        name='T2 an action falls through to the generic sentence',
        path=TRAIL,
        old="            SupportAccessAudit::USED => __('Support used the access'),",
        new="",
        test_file=TEST,
        filter='test_every_recorded_action_has_a_sentence_of_its_own',
    ),
    Mutation(
        name='T3 the shown details become whatever is in new_values',
        path=TRAIL,
        old="        foreach (self::SHOWN_DETAILS as $key) {\n            if (! array_key_exists($key, $values)) {\n                continue;\n            }",
        new="        foreach (array_keys($values) as $key) {\n            if (! array_key_exists($key, $values)) {\n                continue;\n            }",
        test_file=TEST,
        filter='test_an_unlisted_detail_key_is_not_rendered',
    ),
    Mutation(
        name='T4 the actor is not named',
        path=TRAIL,
        old="                'actor_name' => $row->user_id === null ? null : ($actors[(int) $row->user_id] ?? null),",
        new="                'actor_name' => null,",
        test_file=TEST,
        filter='test_the_merchant_reads_what_support_did_in_both_languages',
    ),
    Mutation(
        name='T5 the ceiling is ignored so a cut list never says so',
        path=TRAIL,
        old="        $truncated = $rows->count() > self::LIMIT;",
        new="        $truncated = false;",
        test_file=TEST,
        filter='test_the_trail_is_bounded_and_says_when_it_is_cut',
    ),
    Mutation(
        name='T6 a closed vocabulary prints its machine value',
        path=TRAIL,
        old="                'impersonation' => __('Signed in as you'),",
        new="                'impersonation' => 'impersonation',",
        test_file=TEST,
        filter='test_every_closed_vocabulary_value_has_a_sentence',
    ),
    Mutation(
        name='T7 the empty state renders an empty list',
        path=VIEW,
        old="                    @if (count($ssTrail['events']) === 0)",
        new="                    @if (false)",
        test_file=TEST,
        filter='test_a_grant_with_no_events_says_so_rather_than_showing_an_empty_list',
    ),
    Mutation(
        name='T8 the uses are filtered out, leaving the tally with no list',
        path=TRAIL,
        old="            ->whereIn('action', SupportAccessAudit::actions())",
        new="            ->whereIn('action', [SupportAccessAudit::REQUESTED, SupportAccessAudit::CONSENTED, SupportAccessAudit::REVOKED])",
        test_file=TEST,
        filter='test_the_merchant_reads_what_support_did_in_both_languages',
    ),
]

if __name__ == '__main__':
    sys.exit(main(MUTATIONS))
