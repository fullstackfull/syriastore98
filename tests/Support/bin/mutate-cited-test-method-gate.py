#!/usr/bin/env python3
r"""
MUTATIONS FOR THE CITED-TEST-METHOD GATE — the blind spot that let a citation asserting the
OPPOSITE of the code pass a REQUIRED CI job.

`CitedMethodsExistTest` requires parentheses and resolved short names against `app/` only. Two
consequences, and the second is the one that hid the defect:

  * a citation naming a TEST class was unresolvable and was `continue`d — a silent skip, which is
    indistinguishable from no check at all;
  * a citation written WITHOUT `()` was never a citation to it at any universe, and that is how
    the examined one escaped: a requirement row named a `test_the_durable_reference_exists_and_is_
    wired_into_no_order_writer_yet` on `GatewayReplayGuardCensusTest` (written here apart from its
    class on purpose) long after that case had been RENAMED and its behaviour inverted.

MEASURED, so the two axes are not confused: widening the universe to `tests/` and `database/` makes
**205** more citations resolvable and finds **0** bad ones — it would NOT have caught the example.
The parenthesis-less shape is **534** of the **548** test-method citations in the corpus.

NINE MUTATIONS, covering every limb that could pass for the wrong reason:

  1. a FABRICATED test-class citation planted in a real corpus file -> the verdict must fail.
  2. a citation of a REAL test method planted the same way -> must stay GREEN. Without this, a
     gate that reported everything would look identical to one that works.
  3. one of the thirteen corrections this change made, reverted -> must fail. A fix nobody can
     break was never load-bearing.
  4. a declared-stale entry deleted -> its site becomes an undeclared finding and must fail.
  5. a declared-stale citation CORRECTED in the corpus but left declared -> the both-directions
     assertion must fail. This is what stops the declared set becoming a parking space.
  6. the fixture exemption widened from per-name to the whole file -> the one REAL stale citation
     in that file goes dark and the declared set no longer matches. This mutation exists because
     the first design DID exempt the whole file and did hide that finding.
  7. the line-wrap prefix rule disabled -> wrapped citations become findings and the verdict must
     fail, which is what the rule is for (73 findings where there are 22).
  8. the prefix rule made UNCONDITIONAL -> every complete citation is satisfied by any method
     sharing its start, and mutation 1's fabrication would be accepted. Must fail.
  9. `CitedMethodsExistTest`'s universe reverted to `app/` alone -> A DECLARED SURVIVOR, and the
     most informative result in this file: that test CANNOT see its own blind spot being
     reintroduced, because the loss is a skip and a skip is silent. What notices is its own
     `MIN_VERIFIED_CITATIONS` premise, which is a FLOOR and therefore only notices a large loss.
     Recorded here so nobody assumes the widening is self-protecting.

Run from the repository root:
  python3 tests/Support/bin/mutate-cited-test-method-gate.py
"""

import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, main  # noqa: E402

GATE = 'tests/Unit/Governance/CitedTestMethodsExistTest.php'
OLD_GATE = 'tests/Unit/Governance/CitedMethodsExistTest.php'
GUARD = 'app/Http/Middleware/BulkDeleteTenantGuard.php'
REGISTER = 'docs/development/MASTER-PLAN-GAP-REGISTER.md'

VERDICT = 'test_every_cited_test_method_exists_on_the_class_the_citation_names'
DECLARED = 'test_every_declared_stale_citation_is_still_there_and_still_stale'

# A real anchor in a real corpus file, used as the place to plant citations.
ANCHOR = "    /** The same first-party roots whose comments and strings carry citations. */"

MUTATIONS = [
    Mutation(
        name='1. a fabricated citation of a test class is planted in a real corpus file',
        path=GATE,
        old=ANCHOR,
        new="    /** Planted: AuctionBidForgeryTest" + "::test_" + "a_case_this_class_does_not_have. */\n" + ANCHOR,
        test_file=GATE,
        filter=VERDICT,
    ),
    Mutation(
        name='2. a citation of a REAL test method is planted the same way -- MUST STAY GREEN, or '
             'the gate reports everything and means nothing',
        path=GATE,
        old=ANCHOR,
        new="    /** Planted: AuctionBidForgeryTest" + "::test_" + "a_customer_cannot_forge_a_bid_for_another_customer. */\n" + ANCHOR,
        test_file=GATE,
        filter=VERDICT,
        expected='survives',
    ),
    Mutation(
        name="3. one of this change's thirteen corrections, reverted",
        path=GUARD,
        old='BulkDeleteAuthorizationTest::test_this_guard_mirrors_every_type_and_class_the_controller_maps',
        new='BulkDeleteAuthorizationTest::test_this_guard_knows_every_type_the_controller_knows',
        test_file=GATE,
        filter=VERDICT,
    ),
    Mutation(
        name='4. a declared-stale entry is deleted, so its site becomes an undeclared finding',
        path=GATE,
        old="            'class' => 'CodStateMachineTest',",
        new="            'class' => 'CodStateMachineTestRenamedSoTheEntryNoLongerMatches',",
        test_file=GATE,
        filter=VERDICT,
    ),
    Mutation(
        name='5. a declared-stale citation is CORRECTED in the corpus and left declared -- the '
             'anti-parking direction',
        path=REGISTER,
        old='MerchantJourneyTest::test_control_the_plan_seat_cascade_can_deactivate_the_subject_itself',
        new='MerchantJourneyTest::test_control_the_plan_seat_cascade_does_not_deactivate_the_subject_itself',
        test_file=GATE,
        filter=DECLARED,
    ),
    Mutation(
        name='6. the fixture exemption is widened from per-name to the whole file, which is what '
             "the first design did and what hid a real finding",
        path=GATE,
        old="                    if (in_array($cut === false ? $cited : substr($cited, $cut + 1), $fixtureNames, true)) {",
        new="                    if ($fixtureNames !== []) {",
        test_file=GATE,
        filter=DECLARED,
    ),
    Mutation(
        name='7. the line-wrap prefix rule is disabled, so every wrapped citation reads as absent',
        path=GATE,
        old="                'prefix' => $end >= strlen($trimmed) || str_ends_with($method, '_'),",
        new="                'prefix' => false,",
        test_file=GATE,
        filter=VERDICT,
    ),
    Mutation(
        name='8. the prefix rule is made UNCONDITIONAL, so any citation sharing a start with any '
             'test is accepted',
        path=GATE,
        old="                'prefix' => $end >= strlen($trimmed) || str_ends_with($method, '_'),",
        new="                'prefix' => true,",
        test_file=GATE,
        filter='test_a_wrapped_citation_is_read_as_a_prefix_and_a_wrong_prefix_still_fails',
    ),
    Mutation(
        name="9. the OLD gate's universe is reverted to `app/` alone -- DECLARED SURVIVOR: the loss "
             'is a silent skip, so that test cannot see its own blind spot return',
        path=OLD_GATE,
        # RE-POINTED 2026-12-03. The anchor named `phpFilesIn($path)`; the helper is now
        # `filesIn($path, $extension)`, so the mutation had been applying to NOTHING and
        # printing "anchor appears 0 times" where nobody was reading. Found by `--check`,
        # which this file could not run until it stopped calling `run()` directly.
        old="        $roots = array_merge(\n            $this->filesIn(base_path('app'), 'php'),\n            $this->filesIn(base_path('tests'), 'php'),\n            $this->filesIn(base_path('database'), 'php')\n        );",
        new="        $roots = $this->filesIn(base_path('app'), 'php');",
        test_file=OLD_GATE,
        filter='test_every_cited_method_exists_on_the_class_the_citation_names',
        expected='survives',
    ),
]

if __name__ == '__main__':
    sys.exit(main(MUTATIONS))
