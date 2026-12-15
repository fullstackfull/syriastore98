#!/usr/bin/env python3
r"""
`D1` / `GAP-226` — MUTATIONS FOR THE RECOVERY ACTIVATION POINT.

The owner's ruling: *"Classify abandoned-cart recovery nudges as promotional by default. Respect
explicit consent, opt-out and applicable legal requirements. Release only eligible candidates
detected after the approved activation point. No retrospective bulk sending."*

Fourteen one-change mutations, each applied alone, run and reverted. They attack the ruling's three
claims rather than the file's syntax:

  PROMOTIONAL BY DEFAULT
   1. the classification becomes transactional, so a recovery nudge needs no consent at all
   2. the classification becomes operational -- the subtler version: still "not marketing", and
      `needsConsent()` is false for it too
   3. the single answer becomes a lookup over `RecoveryCandidates::KINDS` with a transactional
      fallback, which is the exact defect the inversion forecloses: every NAMED kind stays
      promotional and a kind added later is consent-free by omission

  THE ACTIVATION POINT ITSELF
   4. an unset activation point is read as "no line", so every row becomes eligible -- the
      retrospective bulk send
   5. the strict safe-set reader goes back to `CarbonImmutable::parse()`, which answers year -1 for
      a MySQL zero-date and makes every row post-activation. This is the DEFECT THE TEST FOUND in
      the first form of the method, so the mutation is a regression guard for a real fix
   6. the explicit `Z` format is dropped from the safe set -- A DECLARED SURVIVOR, measured. On
      PHP 8.3.6 `createFromFormat('!Y-m-d\TH:i:sP', '2026-06-15T11:22:33Z')` SUCCEEDS and yields
      `+00:00`, so every value the `\Z` entry accepts the `P` entry also accepts, identically; the
      `\Z` entry additionally refuses `+00:00` and `+03:00`, which `P` takes. The entry is KEPT
      rather than deleted because that is a parser edge of one build, and the project skill records
      a required CI job going red on exactly such a pin (`ubuntu-26.04`, PHP 8.3.36, a newer
      libxml). Two formats that agree cost nothing; a build whose `P` stops taking `Z` would
      otherwise refuse a spelling this project documents as accepted. THE HARNESS CHECKS THIS
      EQUIVALENCE IN BOTH DIRECTIONS: if a future build makes `P` refuse `Z`, this mutation becomes
      CAUGHT and the run FAILS, which sends a reader to this paragraph rather than letting the
      reasoning rot silently
   7. the `!` is dropped from the format match, so unstated fields come from "now" instead of being
      zeroed and `2026-06-15` means a different instant on every run
   8. the error/warning check is dropped, so a value that merely starts like a date is accepted

  THE BOUNDARY AND THE ORDER
   9. `lessThanOrEqualTo` becomes `lessThan`, so a candidate detected in the same second as the
      approval is released -- "detected AFTER" read as "not before"
  10. a null `detected_at` is read as post-activation rather than pre. THIS ONE SURVIVED THE FIRST
      RUN and the gap was real: no case in the file had a null detection time, because the column is
      never null today. `test_a_candidate_with_no_detection_time_is_ineligible` was written for it,
      and nulls the column through the raw table because `detected_at` is not fillable
  11. the activation check is moved BELOW the consent and cadence checks, so configuring either one
      releases the backlog. This is the mutation that matters most: the refusal's PERMANENCE is the
      whole of "no retrospective bulk sending"

  CONSENT AND OPT-OUT
  12. the consent projection is ignored
  12b. the projection is read for the WRONG STORE -- one tenant's permission releasing another's row
  12c. "anything but silence" counts as permission, so a WITHDRAWAL and a SUPPRESSION both release.
       This is the mutation the ruling's "respect explicit consent, opt-out" turns on, and it is the
       one a weaker test cannot see: a case that drives only "no record" against "granted" cannot
       tell `permitsMarketing()` from `!== None`
  13. the address check is dropped

  THE TRUTHFUL INDICATOR
  14. the permanently-ineligible count drops its store predicate, so one merchant's screen reports
      another's rows. This model is NOT in `config/tenancy.php`'s `scoped_models`, so no global
      scope would supply the predicate back

ONE DECLARED SURVIVOR (6), measured on this build and explained above rather than deleted. One
further mutation deliberately is NOT in the list, and the reason is recorded here rather than filed
as a survivor: `RecoveryRelease` deliberately does NOT call `MarketingSendGate::decide()`, so there
is no mutation here that swaps `wouldHold` for `send`. The first form of the class did call it, and
`ConsentLedgerCensusTest` flagged it as a third `->decide()` caller -- correctly, and substantively
rather than procedurally, because `decide()` answers ALLOW in `report` mode and a release authority
that reads that as "consent verified" is wrong in the dangerous direction. The class reads
`ConsentLedger::stateOf()` instead, which is the path that census's own docblock names as sanctioned,
and `RecoveryRelease.php` is registered in `GATE_MODE_READERS` -- a list that still holds it to the
`->decide()` ban and to naming no sender.

A `!!` line means the run proved nothing (anchor missed, or the filter matched no test) and is
counted as a survivor, per `mutate.py`'s own three-ways-a-run-lies guard.

Run: `python3 tests/Support/bin/mutate-d1-recovery-activation.py` from the repository root.
"""

from __future__ import annotations

import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))

from mutate import Mutation, run  # noqa: E402

RELEASE = 'app/Support/Marketing/RecoveryRelease.php'
TEST = 'tests/Feature/Marketing/RecoveryReleaseEligibilityTest.php'

MUTATIONS = [
    # ---- PROMOTIONAL BY DEFAULT -------------------------------------------------------------
    Mutation(
        name='1. recovery nudges become transactional',
        path=RELEASE,
        old='    public static function messageClassFor(string $kind): MessageClass\n    {\n        return MessageClass::Marketing;',
        new='    public static function messageClassFor(string $kind): MessageClass\n    {\n        return MessageClass::Transactional;',
        test_file=TEST,
        filter='test_every_recovery_kind_is_promotional_including_an_unknown_one',
    ),
    Mutation(
        name='2. recovery nudges become operational (also needs no consent)',
        path=RELEASE,
        old='        return MessageClass::Marketing;\n    }\n\n    /** True only of a verdict',
        new='        return MessageClass::Operational;\n    }\n\n    /** True only of a verdict',
        test_file=TEST,
        filter='test_the_promotional_classification_requires_consent',
    ),
    Mutation(
        name='3. a lookup over KINDS with a transactional fallback (consent-free by omission)',
        path=RELEASE,
        old='        return MessageClass::Marketing;\n    }\n\n    /** True only of a verdict',
        new='        return in_array($kind, array_keys(RecoveryCandidates::KINDS), true)\n            ? MessageClass::Marketing\n            : MessageClass::Transactional;\n    }\n\n    /** True only of a verdict',
        test_file=TEST,
        filter='test_every_recovery_kind_is_promotional_including_an_unknown_one',
    ),

    # ---- THE ACTIVATION POINT ITSELF --------------------------------------------------------
    Mutation(
        name='4. an unset activation point releases everything',
        path=RELEASE,
        old='        if ($activation === null) {\n            return self::VERDICT_NO_ACTIVATION_POINT;\n        }',
        new='        if ($activation === null) {\n            $activation = CarbonImmutable::createFromTimestamp(0);\n        }',
        test_file=TEST,
        filter='test_with_no_activation_point_nothing_is_eligible',
    ),
    Mutation(
        name='5. back to CarbonImmutable::parse (the zero-date defect)',
        path=RELEASE,
        old="        foreach (self::ACCEPTED_FORMATS as $format) {",
        new="        try {\n            return CarbonImmutable::parse($value);\n        } catch (\\Throwable) {\n            return null;\n        }\n\n        foreach (self::ACCEPTED_FORMATS as $format) {",
        test_file=TEST,
        filter='test_an_unparseable_activation_point_is_read_as_unset',
    ),
    Mutation(
        name="6. the explicit Z format dropped (DECLARED SURVIVOR -- P accepts Z on this build)",
        path=RELEASE,
        old="        'Y-m-d\\TH:i:s\\Z',\n    ];",
        new="    ];",
        test_file=TEST,
        filter='test_each_accepted_activation_spelling_reads_back_as_itself',
        expected='survives',
    ),
    Mutation(
        name="7. the ! is dropped, so unstated fields come from 'now'",
        path=RELEASE,
        old="createFromFormat('!' . $format, $value)",
        new="createFromFormat($format, $value)",
        test_file=TEST,
        filter='test_each_accepted_activation_spelling_reads_back_as_itself',
    ),
    Mutation(
        name='8. the error/warning check is dropped',
        path=RELEASE,
        old='            if ($parsed !== false && $exact) {',
        new='            if ($parsed !== false) {',
        test_file=TEST,
        filter='test_an_unparseable_activation_point_is_read_as_unset',
    ),

    # ---- THE BOUNDARY AND THE ORDER ---------------------------------------------------------
    Mutation(
        name='9. the instant itself counts as after itself',
        path=RELEASE,
        old='CarbonImmutable::parse($detected)->lessThanOrEqualTo($activation)',
        new='CarbonImmutable::parse($detected)->lessThan($activation)',
        test_file=TEST,
        filter='test_a_candidate_detected_at_the_activation_instant_is_ineligible',
    ),
    Mutation(
        name='10. a null detection time reads as post-activation',
        path=RELEASE,
        old='        if ($detected === null || CarbonImmutable::parse($detected)->lessThanOrEqualTo($activation)) {',
        new='        if ($detected !== null && CarbonImmutable::parse($detected)->lessThanOrEqualTo($activation)) {',
        test_file=TEST,
        filter='test_a_candidate_with_no_detection_time_is_ineligible',
    ),
    Mutation(
        name='11. the activation check moves below consent and cadence',
        path=RELEASE,
        old='''        if ($detected === null || CarbonImmutable::parse($detected)->lessThanOrEqualTo($activation)) {
            return self::VERDICT_BEFORE_ACTIVATION;
        }

        if ($this->gate->mode($channel) !== MarketingSendGate::MODE_ENFORCE) {
            return MarketingRecoveryCandidate::HELD_CONSENT_OFF;
        }

        if ($this->throttle->minIntervalSeconds() === null) {
            return MarketingRecoveryCandidate::HELD_NO_CADENCE;
        }''',
        new='''        if ($this->gate->mode($channel) !== MarketingSendGate::MODE_ENFORCE) {
            return MarketingRecoveryCandidate::HELD_CONSENT_OFF;
        }

        if ($this->throttle->minIntervalSeconds() === null) {
            return MarketingRecoveryCandidate::HELD_NO_CADENCE;
        }

        if ($detected === null || CarbonImmutable::parse($detected)->lessThanOrEqualTo($activation)) {
            return self::VERDICT_BEFORE_ACTIVATION;
        }''',
        test_file=TEST,
        filter='test_no_other_gate_can_release_a_pre_activation_candidate',
    ),

    # ---- CONSENT AND OPT-OUT ----------------------------------------------------------------
    Mutation(
        name='12. the consent projection is ignored',
        path=RELEASE,
        old='        if (! $state->permitsMarketing()) {',
        new='        if (false) {',
        test_file=TEST,
        filter='test_the_verdict_follows_the_consent_ledger',
    ),
    Mutation(
        name='12b. the consent projection is read for the WRONG STORE',
        path=RELEASE,
        old='        $state = $this->ledger->stateOf($storeId, $channel, $address);',
        new='        $state = $this->ledger->stateOf($storeId + 1, $channel, $address);',
        test_file=TEST,
        filter='test_another_stores_grant_does_not_release_this_stores_candidate',
    ),
    Mutation(
        name='12c. a suppression or withdrawal counts as permission (any state but none)',
        path=RELEASE,
        old='        if (! $state->permitsMarketing()) {',
        new='        if ($state === \\App\\Support\\Marketing\\ConsentState::None) {',
        test_file=TEST,
        filter='test_the_verdict_follows_the_consent_ledger',
    ),
    Mutation(
        name='13. the address check is dropped',
        path=RELEASE,
        old="        if ($address === null || trim($address) === '') {\n            return self::VERDICT_NO_ADDRESS;\n        }",
        new="        if (false) {\n            return self::VERDICT_NO_ADDRESS;\n        }",
        test_file=TEST,
        filter='test_a_candidate_with_no_address_is_not_releasable',
    ),

    # ---- THE TRUTHFUL INDICATOR -------------------------------------------------------------
    Mutation(
        name='14. the permanently-ineligible count drops its store predicate',
        path=RELEASE,
        old='        return (int) MarketingRecoveryCandidate::forStore($storeId)',
        new='        return (int) MarketingRecoveryCandidate::query()',
        test_file=TEST,
        filter='test_the_permanently_ineligible_count_is_measured_not_guessed',
    ),
]

if __name__ == '__main__':
    sys.exit(run(MUTATIONS))
