#!/usr/bin/env python3
"""
`KYC-002`, THE OPERATOR'S HALF — DOES THE ROSTER'S TEST SUITE ACTUALLY NOTICE?

The feature is a READER: it changes nothing, writes nothing and refuses nobody. So every claim it
makes is a claim about arithmetic and about words on a screen, and both are the kind of thing a test
can appear to assert while asserting nothing. The mutations below are the ones that would make the
operator screen LIE rather than break:

  M1  counts the stored status instead of the expiry date — the exact defect the feature exists to
      fix, and the one a screen written the obvious way would have.
  M2  drops the grace window from the lapse boundary.
  M3  moves the boundary by one day.
  M4  hides an authority that holds nothing, so an unconfigured cell reads as an absence.
  M5  stops allowlisting the authority filter, so request input becomes a predicate.
  M6  humanises the untranslated status, which is invisible to an English reader.
  M7  prints the machine status on the page again.
  M8  removes the sentence saying what a lapse costs. Until `D-29` that sentence said a lapse cost
      NOTHING and this mutation guarded an unanswered owner decision from reading as a decided one;
      the ruling landed on 2026-12-06 and the sentence, the assertion and this anchor moved with it.
  M9  drops a verification with no expiry date out of the verified list.
  M10 ignores the notice window, so everything approved reads as expiring soon.
"""

import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, main  # noqa: E402

SERVICE = 'app/Services/Kyc/KycRoster.php'
VIEW = 'resources/views/kyc/queue.blade.php'
TEST = 'tests/Feature/Kyc/OperatorSeesTheVerifiedPopulationTest.php'

MUTATIONS = [
    Mutation(
        name='M1 the roster counts the stored status instead of the date',
        path=SERVICE,
        old="                'current' => max(0, $approved - $lapsed),",
        new="                'current' => $approved,",
        test_file=TEST,
        filter='test_the_roster_and_the_gate_agree_on_every_boundary_day',
    ),
    Mutation(
        name='M2 the lapse boundary forgets the grace window',
        path=SERVICE,
        old="        return $at->copy()->subDays(self::graceDays())->startOfDay()->toDateString();",
        new="        return $at->copy()->startOfDay()->toDateString();",
        test_file=TEST,
        filter='test_the_roster_and_the_gate_agree_on_every_boundary_day',
    ),
    Mutation(
        name='M3 the lapse boundary moves by one day',
        path=SERVICE,
        old="        return $at->copy()->subDays(self::graceDays())->startOfDay()->toDateString();",
        new="        return $at->copy()->subDays(self::graceDays())->startOfDay()->addDay()->toDateString();",
        test_file=TEST,
        filter='test_the_roster_and_the_gate_agree_on_every_boundary_day',
    ),
    Mutation(
        name='M4 an authority holding nothing is hidden',
        path=SERVICE,
        old="            $rows[$authority] = [",
        new="            if ($approved === 0) { continue; }\n            $rows[$authority] = [",
        test_file=TEST,
        filter='test_every_authority_gets_its_own_row_and_none_is_conflated',
    ),
    Mutation(
        name='M5 the authority filter stops being an allowlist',
        path=SERVICE,
        old="        $only = is_string($authority) && KycAuthority::isKnown($authority)\n            ? KycAuthority::normalise($authority)\n            : null;",
        new="        $only = is_string($authority) && $authority !== '' ? $authority : null;",
        test_file=TEST,
        filter='test_the_authority_filter_is_an_allowlist_and_request_input_reaches_no_predicate',
    ),
    Mutation(
        name='M6 the untranslated status is humanised instead of left machine-readable',
        path=SERVICE,
        old="        return Lang::has($key) ? (string) __($key) : $status;",
        new="        return Lang::has($key) ? (string) __($key) : ucfirst(str_replace('_', ' ', $status));",
        test_file=TEST,
        filter='test_every_status_either_model_can_hold_has_a_label_in_both_locales',
    ),
    Mutation(
        name='M7 the queue prints the machine status again',
        path=VIEW,
        old="""<x-ss.status-badge
                                            :tone="$document->status === \\App\\Models\\KycDocument::APPROVED ? 'success' : ($document->status === \\App\\Models\\KycDocument::REJECTED || $document->status === \\App\\Models\\KycDocument::EXPIRED ? 'danger' : 'neutral')"
                                            :label="\\App\\Services\\Kyc\\KycRoster::statusLabel($document->status)" />""",
        new="""<span class="ss-muted">{{ $document->status }}</span>""",
        test_file=TEST,
        filter='test_a_document_status_is_never_printed_raw_on_the_queue',
    ),
    Mutation(
        name='M8 the screen stops saying what a lapse costs',
        path=VIEW,
        old="            {{ __('When a verification lapses, withdrawals from that store\\'s balance are paused until a current document is approved. The store keeps selling, its orders are unaffected, and payments into its balance carry on. Nothing else changes: no suspension, and no change to its plan.') }}",
        new="            {{ __('Verification across the platform') }}",
        test_file=TEST,
        filter='test_the_lapsed_record_is_on_the_screen_in_both_languages',
    ),
    Mutation(
        name='M9 a verification with no expiry date falls out of the verified list',
        path=SERVICE,
        old="                $query->whereNull('expires_on')->orWhere('expires_on', '>=', $cutoff);",
        new="                $query->where('expires_on', '>=', $cutoff);",
        test_file=TEST,
        filter='test_premise_an_approved_record_is_absent_from_the_queue_and_present_in_the_roster',
    ),
    Mutation(
        name='M10 the notice window is ignored, so everything approved expires soon',
        path=SERVICE,
        old="            ->where('expires_on', '<=', $at->copy()->addDays($notice)->toDateString())",
        new="",
        test_file=TEST,
        filter='test_the_notice_window_separates_what_lapses_soon_from_what_already_has',
    ),
]

if __name__ == '__main__':
    main(MUTATIONS)
