#!/usr/bin/env python3
r"""
`MKT-008` — MUTATIONS FOR "A STATUS COLUMN IS NOT A RECORD OF AGREEMENT".

THE QUESTION THIS ROSTER ASKS. The owner's ruling of 2026-12-06 is that `enforce` mode gates on an
affirmative, timestamped, sourced consent event for that address in that store, not superseded by a
withdrawal -- a legacy or imported row with no affirmative event does not count. Four files carry
that rule:

  * `app/Services/Marketing/ConsentLedger.php`        the definition (`affirmativeGrant()`)
  * `app/Services/Marketing/MarketingSendGate.php`    the seam every send passes
  * `app/Support/Marketing/CampaignAudience.php`      the composer's own copy of the question
  * `app/Support/Marketing/CampaignOutcome.php`       what the merchant is told, and how it groups

WHY A ROSTER AT ALL, when the suite was GREEN the moment the rule was written. That is the whole
reason: every event this product writes already qualifies, so the new code refuses nothing a real
shopper did and the existing 967 marketing tests could not tell whether the rule was there. A green
suite before and after a behaviour change is exactly CLAUDE.md's "passes for the wrong reason", and
the only honest answer is to break the rule on purpose and watch something go red.

TWO AXES ARE MUTATED SEPARATELY, because they fail differently: the DEFINITION (what counts as
evidence) and the REACH (which callers ask). A definition that is right but asked in only one of the
two places ships a preview that disagrees with the send, which CLAUDE.md records as a real defect on
the coupon path this week.

THIS IS A DECISION ABOUT OUR OWN RECORDS. It says what this product treats as a record of agreement
before it sends on a merchant's behalf; it is not a determination about anybody's obligations, and
no rule outside this product is its basis.
"""

import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))

from mutate import Mutation, main  # noqa: E402

LEDGER = 'app/Services/Marketing/ConsentLedger.php'
GATE = 'app/Services/Marketing/MarketingSendGate.php'
AUDIENCE = 'app/Support/Marketing/CampaignAudience.php'
OUTCOME = 'app/Support/Marketing/CampaignOutcome.php'

EVIDENCE = 'tests/Feature/Marketing/ConsentEvidenceGateTest.php'

MUTATIONS = [
    # ---------------------------------------------------------------------------------------------
    # The definition: what counts as evidence
    # ---------------------------------------------------------------------------------------------
    Mutation(
        name='1. the rule is withdrawn entirely: the projection column is believed again',
        path=LEDGER,
        old="        $state = ConsentState::None;\n        $grant = null;",
        new="        return ['occurred_at' => (string) now(), 'source' => 'projection', 'event_id' => 0];\n\n        $state = ConsentState::None;\n        $grant = null;",
        test_file=EVIDENCE,
        # THE HEADLINE CASE. If this survived, the whole slice would be unmeasured.
        filter='test_an_imported_granted_row_with_no_event_behind_it_does_not_permit_a_send',
    ),
    Mutation(
        name='2. ANY event behind the row counts, so a withdrawal-only log permits a send',
        path=LEDGER,
        old="        if ($state !== ConsentState::Granted || $grant === null) {\n            return null;\n        }",
        new="        if ($grant === null) {\n            return null;\n        }",
        test_file=EVIDENCE,
        filter='test_a_grant_superseded_by_a_withdrawal_is_not_an_affirmative_grant',
    ),
    Mutation(
        name='3. the LATEST `granted` row is taken as the agreement, rather than the one that began the agreement in force',
        path=LEDGER,
        old="                if ($state === ConsentState::Granted && $before !== ConsentState::Granted) {",
        new="                if ($kind === ConsentEvent::Granted) {",
        test_file=EVIDENCE,
        # MEASURED, AND IT CORRECTED THE ROSTER. Filtered on the SUPPRESSED case this mutation
        # SURVIVED, because the final-state guard refuses a suppressed contact whichever event was
        # tracked -- so the suppressed case does not measure the transition check at all, and
        # believing it did would have left the only decision this check makes unguarded. What sees
        # it is which grant is reported when somebody agreed twice.
        filter='test_a_repeated_grant_does_not_move_the_date_of_the_agreement_in_force',
    ),
    Mutation(
        name='4. a blank source counts, so "where did they agree?" has no answer',
        path=LEDGER,
        old="        if ($grant['occurred_at'] === null || $grant['occurred_at'] === '' || $grant['source'] === '') {",
        new="        if ($grant['occurred_at'] === null || $grant['occurred_at'] === '') {",
        test_file=EVIDENCE,
        filter='test_an_event_with_no_source_does_not_count',
    ),
    Mutation(
        name='5. no time anywhere counts, so "when did they agree?" has no answer',
        path=LEDGER,
        old="        if ($grant['occurred_at'] === null || $grant['occurred_at'] === '' || $grant['source'] === '') {",
        new="        if ($grant['source'] === '') {",
        test_file=EVIDENCE,
        filter='test_an_event_with_no_time_at_all_does_not_count_but_a_created_at_alone_does',
    ),
    Mutation(
        name='6. `created_at` is NOT read as a fallback, so an older row is punished for the schema',
        path=LEDGER,
        old="                    $when = $event->getAttributes()['occurred_at'] ?? ($event->getAttributes()['created_at'] ?? null);",
        new="                    $when = $event->getAttributes()['occurred_at'] ?? null;",
        test_file=EVIDENCE,
        # THE OTHER DIRECTION OF THE SAME CASE: too strict is also a defect, and it is the one a
        # roster of refusals would never notice.
        filter='test_an_event_with_no_time_at_all_does_not_count_but_a_created_at_alone_does',
    ),
    Mutation(
        name='7. the first grant in the log is reported rather than the one in force',
        path=LEDGER,
        old="                if ($state === ConsentState::Granted && $before !== ConsentState::Granted) {\n                    $when",
        new="                if ($state === ConsentState::Granted && $before !== ConsentState::Granted && $grant === null) {\n                    $when",
        test_file=EVIDENCE,
        filter='test_a_grant_superseded_by_a_withdrawal_is_not_an_affirmative_grant',
    ),
    Mutation(
        name='8. the store is dropped from the evidence read, so one store lends another its agreement',
        path=LEDGER,
        old="        MarketingConsentEvent::query()\n            ->where('store_id', $storeId)\n            ->where('channel', $channel->value)\n            ->where('purpose', $purpose)\n            ->where('address_hash', ContactAddress::hash($storeId, $channel, $normalised))\n            ->orderBy('id')\n            ->lazyById(500)\n            ->each(function (MarketingConsentEvent $event) use (&$state, &$grant): void {",
        new="        MarketingConsentEvent::query()\n            ->where('channel', $channel->value)\n            ->where('purpose', $purpose)\n            ->whereNotNull('address_hash')\n            ->orderBy('id')\n            ->lazyById(500)\n            ->each(function (MarketingConsentEvent $event) use (&$state, &$grant): void {",
        test_file=EVIDENCE,
        filter='test_one_stores_agreement_is_not_another_stores',
    ),
    Mutation(
        name='9. the channel is dropped, so an SMS agreement permits an email',
        path=LEDGER,
        old="            ->where('channel', $channel->value)\n            ->where('purpose', $purpose)\n            ->where('address_hash', ContactAddress::hash($storeId, $channel, $normalised))\n            ->orderBy('id')\n            ->lazyById(500)\n            ->each(function (MarketingConsentEvent $event) use (&$state, &$grant): void {",
        new="            ->where('purpose', $purpose)\n            ->where('store_id', $storeId)\n            ->orderBy('id')\n            ->lazyById(500)\n            ->each(function (MarketingConsentEvent $event) use (&$state, &$grant): void {",
        test_file=EVIDENCE,
        filter='test_another_channels_agreement_is_not_this_channels',
    ),

    # ---------------------------------------------------------------------------------------------
    # The reach: which callers ask
    # ---------------------------------------------------------------------------------------------
    Mutation(
        name='10. the SEAM stops asking, so the rule holds only in the composer',
        path=GATE,
        old="            if ($this->ledger->affirmativeGrant($storeId, $channel, $address) === null) {\n                return self::NO_CONSENT_EVIDENCE;\n            }",
        new="            if (false) {\n                return self::NO_CONSENT_EVIDENCE;\n            }",
        test_file=EVIDENCE,
        filter='test_an_imported_granted_row_with_no_event_behind_it_does_not_permit_a_send',
    ),
    Mutation(
        name='11. the hold is reported as the ordinary "no consent recorded", which sends the merchant to ask people who already agreed',
        path=GATE,
        old="                return self::NO_CONSENT_EVIDENCE;",
        new="                return self::NO_CONSENT;",
        test_file=EVIDENCE,
        filter='test_an_imported_granted_row_with_no_event_behind_it_does_not_permit_a_send',
    ),
    Mutation(
        name='12. `report` mode reports the WEAKER rule, so the owner is told enforcement is safe when it is not',
        path=GATE,
        old="            if ($this->ledger->affirmativeGrant($storeId, $channel, $address) === null) {\n                return self::NO_CONSENT_EVIDENCE;\n            }\n\n            return null;",
        new="            return null;",
        test_file=EVIDENCE,
        filter='test_report_mode_reports_the_same_refusal_it_would_enforce',
    ),
    Mutation(
        name='13. the COMPOSER stops asking, so the preview promises an audience the send will not deliver',
        path=AUDIENCE,
        old="        if ($this->ledger->affirmativeGrant($storeId, Channel::Email, $normalised) === null) {",
        new="        if (false) {",
        test_file=EVIDENCE,
        filter='test_the_preview_screen_counts_the_narrowing_and_names_it_in_both_languages',
    ),
    Mutation(
        name='14. the composer folds the new refusal into the old one, which is a different remedy',
        path=AUDIENCE,
        old="                'reason' => CampaignOutcome::REASON_NO_CONSENT_EVIDENCE,",
        new="                'reason' => CampaignOutcome::REASON_NO_CONSENT,",
        test_file=EVIDENCE,
        filter='test_the_campaign_audience_excludes_it_for_its_own_reason',
    ),

    # ---------------------------------------------------------------------------------------------
    # What the merchant is told
    # ---------------------------------------------------------------------------------------------
    Mutation(
        name='15. the reason leaves the exclusion vocabulary, so the narrowing is never counted on the screen',
        path=OUTCOME,
        old="        self::REASON_NO_CONSENT_EVIDENCE,\n        self::REASON_WITHDRAWN,",
        new="        self::REASON_WITHDRAWN,",
        test_file=EVIDENCE,
        # `Campaigns::exclusionReasonsFor()` iterates the closed set, so a reason outside it is
        # EXCLUDED and INVISIBLE -- a silently smaller send, which is the half of the ruling that
        # is about the merchant rather than about the send.
        filter='test_the_merchant_is_told_how_many_were_left_out_and_why_in_both_languages',
    ),
    Mutation(
        name='16. the reason has no sentence of its own and falls through to "Not sent."',
        path=OUTCOME,
        old="            self::REASON_NO_CONSENT_EVIDENCE => 'Your records show no dated agreement for this address, so it was left out. If this address came from an import, ask again before including it.',",
        new="",
        test_file=EVIDENCE,
        filter='test_the_merchant_is_told_how_many_were_left_out_and_why_in_both_languages',
    ),
]

if __name__ == '__main__':
    raise SystemExit(main(MUTATIONS))
