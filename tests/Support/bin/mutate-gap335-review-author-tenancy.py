#!/usr/bin/env python3
"""
`GAP-335` / `CUST-005` — THE REVIEW AUTHOR PREDICATE. Mutation roster.
==================================================================================================

`Gap335ReviewAuthorTenancyTest` was written BEFORE the guard and its negative cases were red on
`4b448d561`, so the first half of this project's TDD rule is already satisfied by the record. This
roster is the second half, made repeatable: each entry removes one limb and names the case that
must notice.

THE ROSTER ALREADY EARNED ITS KEEP ONCE, BEFORE IT WAS COMMITTED. The cast mutation (M6) SURVIVED
the first version of the strictness case, because that case posted `'1abc'` and `'1.9'` -- both of
which cast to **1, the platform operator**, whom the tenant limb refuses anyway. The refusal was
arriving for the right reason by accident, and a cast-based guard passed. The case now posts values
that cast to the store's OWN owner, and M6 is CAUGHT.

M10 WAS ADDED AFTER THE FIRST GATE RUN, AND IT IS THE ONE THAT TURNED A DOCUMENTED PREFERENCE INTO
A MEASURED CONTROL. Both call sites passed `$request->input('user_id')` while every write at both
doors reads `all()`; `input()` never sees a multipart FILE part, so a part named `user_id` was
judged `null` by the guard and assigned by the write. M10 reverts the argument and the file-part
case must notice -- without it, nothing in the suite could tell the two spellings apart, because
every other case posts JSON, where they agree.

TWO ENTRIES ARE AIMED AT THE CENSUS AND THE REACHABILITY ASSERTION RATHER THAN AT BEHAVIOUR (M8,
M9), because `Gap335ReviewAuthorTenancyTest`'s first two cases are the bound on the per-writer
decision: if a seventh writer of `testimonials.user_id` appears, or one of the two doors stops
asking, the behavioural cases cannot see it -- they drive the doors that still ask.
"""

import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))

from mutate import Mutation, main  # noqa: E402

GUARD = 'app/Support/Commerce/ReviewTargetOwnership.php'
API = 'app/Http/Controllers/Api/DashboardController.php'

TEST = 'tests/Feature/Security/Gap335ReviewAuthorTenancyTest.php'
SIBLING = 'tests/Feature/Security/Gap193ReviewPurchaseGateAndTenancyTest.php'

# The two call blocks are byte-identical apart from their indentation, which is what makes each
# anchor unique -- `UpdateReview`'s body is indented four spaces in this file and `AddReview`'s
# eight. The harness asserts each occurs EXACTLY ONCE before writing, so a reindentation of either
# method is reported as "NOT APPLIED, proves nothing" rather than silently measuring nothing.
UPDATE_RETURN = """    if ($authorRefusal !== null) {
        return $this->error(['message' => $authorRefusal], $authorRefusal);
    }"""

ADD_RETURN = """        if ($authorRefusal !== null) {
            return $this->error(['message' => $authorRefusal], $authorRefusal);
        }"""

ADD_CALL = """        $authorRefusal = \\App\\Support\\Commerce\\ReviewTargetOwnership::authorRefusalFor(
            $store,
            $request->user_id
        );"""

UPDATE_CALL = """    $authorRefusal = \\App\\Support\\Commerce\\ReviewTargetOwnership::authorRefusalFor(
        $store,
        $request->user_id
    );"""

MUTATIONS = [
    # ------------------------------------------------------------------ the two call sites
    Mutation(
        name='M1 UpdateReview computes the refusal and ignores it (the F-A row, reopened)',
        path=API,
        old=UPDATE_RETURN,
        new='    // the refusal is discarded',
        test_file=TEST,
        filter='test_a_merchant_cannot_re_point_their_own_review_at_the_platform_operator',
    ),
    Mutation(
        name='M1b and the sibling file\'s inverted known-bad must notice the same removal',
        path=API,
        old=UPDATE_RETURN,
        new='    // the refusal is discarded',
        test_file=SIBLING,
        filter='test_the_admin_api_no_longer_writes_an_unscoped_user_id',
    ),
    Mutation(
        name='M2 AddReview computes the refusal and ignores it',
        path=API,
        old=ADD_RETURN,
        new='        // the refusal is discarded',
        test_file=TEST,
        filter='test_a_merchant_cannot_attribute_a_new_review_to_the_platform_operator',
    ),

    # ------------------------------------------------------------------ the predicate's limbs
    Mutation(
        name='M3 the guard can never refuse anything (every arm answers "no refusal")',
        path=GUARD,
        old="        $message = __('The selected reviewer is not a user of this store.');",
        new='        $message = null;',
        test_file=TEST,
        filter='test_a_merchant_cannot_re_point_their_own_review_at_a_rival_merchant',
    ),
    Mutation(
        name='M4 the tenant limb is dropped: any `users` row that exists is admitted',
        path=GUARD,
        old='        return UserPolicy::merchantTenantRoot($named) === $tenantRoot ? null : $message;',
        new='        return null;',
        test_file=TEST,
        filter='test_a_merchant_cannot_attribute_a_new_review_to_a_rival_merchants_staff',
    ),
    Mutation(
        name='M5 the store-creator limb is dropped: the operator is locked out of their own store',
        path=GUARD,
        old="""        if ((int) $named->id === $tenantRoot) {
            return null;
        }""",
        new='        // the store\'s own creator is no longer admitted by id',
        test_file=TEST,
        filter='test_the_control_the_operator_may_name_themselves_on_their_own_store',
    ),
    Mutation(
        name='M6 `filter_var` relaxed to a cast, so a value that COERCES to an admissible id passes',
        path=GUARD,
        old='        $userId = filter_var($postedUserId, FILTER_VALIDATE_INT);',
        new='        $userId = (int) $postedUserId;',
        test_file=TEST,
        filter='test_an_author_id_that_is_not_strictly_an_integer_is_refused',
    ),
    Mutation(
        name='M7 an unreadable row is admitted instead of refused (fail-open)',
        path=GUARD,
        old="""        if ($named === null) {
            return $message;
        }""",
        new='        if ($named === null) { return null; }',
        test_file=TEST,
        filter='test_a_non_positive_or_unknown_author_id_is_refused',
    ),
    Mutation(
        name='M7b an absent author is refused instead of left alone (the optional write breaks)',
        path=GUARD,
        old="""        if (empty($postedUserId)) {
            return null;
        }""",
        new="        if (empty($postedUserId)) { return __('The selected reviewer is not a user of this store.'); }",
        test_file=TEST,
        filter='test_the_control_an_absent_author_leaves_the_column_alone',
    ),

    # ------------------------------------- the census and the reachability assertion, not behaviour
    Mutation(
        name='M8 a writer appears with a new spelling, which no behavioural case can see',
        path=API,
        old='        $review->user_id         = $request->user_id;',
        new="        $review->user_id         = $request->input('user_id');",
        test_file=TEST,
        filter='test_exactly_two_writers_take_the_author_column_from_request_input',
    ),
    Mutation(
        name='M9 AddReview stops asking the guard at all, which M2 cannot distinguish from M8',
        path=API,
        old=ADD_CALL,
        new='        $authorRefusal = null;',
        test_file=TEST,
        filter='test_the_guard_is_called_by_both_admin_api_writers',
    ),

    # --------------------------------------------- the guard judging a different key from the write
    Mutation(
        name='M10 the guard judges `input()` while the write reads `all()` (the key-mismatch bypass)',
        path=API,
        old=UPDATE_CALL,
        new="""    $authorRefusal = \\App\\Support\\Commerce\\ReviewTargetOwnership::authorRefusalFor(
        $store,
        $request->input('user_id')
    );""",
        test_file=TEST,
        filter='test_an_author_posted_as_a_file_part_is_refused_rather_than_written',
    ),
]

if __name__ == '__main__':
    sys.exit(main(MUTATIONS))
