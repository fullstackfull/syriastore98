#!/usr/bin/env python3
"""
MUTATION PROOF for `P2.5-E-07` / D-42.7's ratchet over the counted set of financial write paths.

THE MUTATIONS ARE WEIGHTED TOWARDS THE TWO MEASUREMENT TRAPS, because both gave the WRONG answer
before they were fixed and the whole census rests on neither returning:

  - comments: 382 of the 1147 raw `getCurrentStore(` mentions are prose, and
    `ProductController::update` read as a money path on the strength of one comment;
  - method bodies: taking a body as far as the next "\\n    }" truncates every long handler in
    StoreFinanceController and reports a guard at the TOP of a method as absent -- it reported all
    five money handlers unguarded when every one has a guard.

A "guard" that notes the state and carries on is mutated too, because that is the shape which reads
exactly like a guard and is not one: the money write below it still happens against store 1.

Run from the repository root:  python3 tests/Support/bin/mutate-p25-e07-financial-writer-census.py
"""

import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, run  # noqa: E402

TEST = 'tests/Unit/Security/FinancialWritersFailClosedTest.php'
FINANCE = 'app/Http/Controllers/StoreFinanceController.php'
CENSUS = 'tests/Support/Security/bin/census-financial-writers-operator-limb.php'

CARRIES = 'test_every_money_handler_that_carries_the_operator_guard_still_carries_it'
RETURNS = 'test_the_guard_returns_rather_than_merely_noting'
PREMISE = 'test_premise_the_census_still_guards_against_both_measurement_traps'

MUTATIONS = [
    # ---- a money handler loses its guard ------------------------------------------------------
    Mutation(
        name='addBalance loses its operator guard (an unchosen operator credits store 1 real money)',
        path=FINANCE,
        old="""        if ($this->operatorHasChosenNoStore()) {
            return $this->refuseUnchosenOperatorStore(
                'addBalance',""",
        new="""        if (false) {
            return $this->refuseUnchosenOperatorStore(
                'addBalance',""",
        test_file=TEST,
        filter=CARRIES,
    ),
    Mutation(
        name='requestWithdrawal loses its operator guard',
        path=FINANCE,
        old="""        if ($this->operatorHasChosenNoStore()) {
            return $this->refuseUnchosenOperatorStore(
                'requestWithdrawal',""",
        new="""        if (false) {
            return $this->refuseUnchosenOperatorStore(
                'requestWithdrawal',""",
        test_file=TEST,
        filter=CARRIES,
    ),
    # `index` is the one-line form, so it is mutated separately -- a mutation list that only
    # matched the multi-line shape would miss it, which is the "short by the spelling nobody
    # thought of" failure in miniature.
    Mutation(
        name='index loses its operator guard (the one-line call shape)',
        path=FINANCE,
        old="""        if ($this->operatorHasChosenNoStore()) {
            return $this->refuseUnchosenOperatorStore('index', redirect()->route('dashboard'));""",
        new="""        if (false) {
            return $this->refuseUnchosenOperatorStore('index', redirect()->route('dashboard'));""",
        test_file=TEST,
        filter=CARRIES,
    ),

    # ---- a guard that notes and carries on ----------------------------------------------------
    Mutation(
        name='deductBalance NOTES the unchosen operator and carries on (reads as a guard, is not one)',
        path=FINANCE,
        old="""        if ($this->operatorHasChosenNoStore()) {
            return $this->refuseUnchosenOperatorStore(
                'deductBalance',""",
        new="""        if ($this->operatorHasChosenNoStore()) {
            Log::warning('operator has chosen no store');
        }
        if (false) {
            return $this->refuseUnchosenOperatorStore(
                'deductBalance',""",
        test_file=TEST,
        filter=RETURNS,
    ),
    Mutation(
        name='a ninth refusal site appears without the census being re-run',
        path=FINANCE,
        old="""    public function withdrawals()
    {""",
        new="""    public function withdrawals()
    {
        if ($this->operatorHasChosenNoStore()) {
            return $this->refuseUnchosenOperatorStore('withdrawals', redirect()->back());
        }""",
        test_file=TEST,
        filter=RETURNS,
    ),

    # ---- the census instrument's two traps ----------------------------------------------------
    Mutation(
        name='the census stops blanking comments (382 prose mentions re-enter the population)',
        path=CENSUS,
        old='    $source = withoutComments((string) file_get_contents($file->getPathname()));',
        new='    $source = (string) file_get_contents($file->getPathname());',
        test_file=TEST,
        filter=PREMISE,
    ),
    Mutation(
        name='the census stops counting braces, so a guard at the top of a long method is missed',
        path=CENSUS,
        old="""            if ($source[$j] === '{') {
                $depth++;""",
        new="""            if ($source[$j] === '(') {
                $depth++;""",
        test_file=TEST,
        filter=PREMISE,
    ),
]

if __name__ == '__main__':
    sys.exit(run(MUTATIONS))
