#!/usr/bin/env python3
"""
P05-03 — MUTATIONS FOR THE TWO NEW DEFINITION RATCHETS.

`P05-03`(a) was that §9 and §12 named no verification test although tests for both existed, and
(c) was that six `/analytics` figures had no definition at all. Naming and writing them is the
one-off; these mutations prove the two ratchets that stop it recurring actually bite.

Run from the repository root:  python3 tests/Support/bin/mutate-p0503-definitions.py
"""

import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, run  # noqa: E402

DOC = 'docs/development/phase-5/PHASE-05-METRIC-DEFINITIONS.md'
TEST = 'tests/Unit/Metrics/MetricDefinitionsAreDocumentedTest.php'

MUTATIONS = [
    Mutation(
        name="§9's verification line is removed again (the P05-03(a) state)",
        path=DOC,
        old='**Verification test.** `P05-03`(a) recorded that this section named none although tests for it\nexisted; these are the tests, named rather than written.',
        new='A paragraph that says nothing about any test.',
        test_file=TEST,
        filter='test_every_numbered_metric_section_names_a_verification_test',
    ),
    Mutation(
        name="§12's verification line is removed again",
        path=DOC,
        old='**Verification test.** `P05-03`(a) recorded that this section named none although tests for it\nexisted; these are the tests. `MetricLayerTest::test_a_customer_who_ordered_twice_is_a_repeat_customer_and_one_who_ordered_once_is_not`',
        new='A paragraph naming no test at all, about `MetricLayerTest_but_not_cited`',
        test_file=TEST,
        filter='test_every_numbered_metric_section_names_a_verification_test',
    ),
    Mutation(
        name='a cited test METHOD no longer exists',
        path=DOC,
        old='`::test_the_remainder_is_stated_when_the_referer_read_is_capped`',
        new='`::test_the_remainder_is_stated_when_the_referer_read_is_capped_renamed`',
        test_file=TEST,
        filter='test_every_test_the_document_cites_resolves_to_a_real_class_and_method',
    ),
    Mutation(
        name='a cited test CLASS no longer exists',
        path=DOC,
        old='`OrderSourceBreakdownFoldsSpellingsTest`',
        new='`OrderSourceBreakdownFoldsSpellingsGoneTest`',
        test_file=TEST,
        filter='test_every_test_the_document_cites_resolves_to_a_real_class_and_method',
    ),
    Mutation(
        name="a new section's Computed-by names a different method from the one registered",
        path=DOC,
        old='`App\\Support\\Metrics\\MerchantAnalyticsFigures::sources()` — a presenter figure,',
        new='`App\\Support\\Metrics\\MerchantAnalyticsFigures::sourcesGone()` — a presenter figure,',
        test_file=TEST,
        filter='test_every_metric_section_names_its_implementing_class',
    ),
    Mutation(
        name='a new section stops naming the method a reader is sent to',
        path=DOC,
        old='`MerchantAnalyticsFigures::sources()`.',
        new='`MerchantAnalyticsFigures::sourcesGone()`.',
        test_file=TEST,
        filter='test_every_presenter_figure_section_names_a_method_that_exists',
    ),
]

if __name__ == '__main__':
    sys.exit(run(MUTATIONS))
