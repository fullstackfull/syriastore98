#!/usr/bin/env python3
"""
`GAP-335-R1` / `CUST-005` — THE PASSIVE REVIEW-AUTHOR DISCLOSURE. Mutation roster.
==================================================================================================

`Gap335R1ReviewAuthorDisclosureTest` was written BEFORE the fix and ten of its thirteen cases were
red on the merge base (the three that were green are the two CONTROLS, which must pass in both
states, and the `user_id = 0` case, which was already empty). This roster is the second half of
this project's stricter TDD rule, made repeatable: each entry removes one limb and names the case
that must notice.

THE ROSTER'S OWN SUBJECT IS THE SHARING, which is why R6-R8 mutate the WRITER's predicate and name
a READER case. `authorEmailFor()` CALLS `authorRefusalFor()` rather than holding a second copy of
*"is this user a user of this store"*, because `ReviewTargetOwnership` exists precisely because six
writers of `testimonials.product_id` each spelled that question inline and the sixth drifted. If
the two ever stop sharing, R6-R8 survive and say so -- no behavioural case can see a second copy
appear.

R12 IS AIMED AT THE CENSUS AND NOT AT BEHAVIOUR, for the reason the `GAP-335` roster gives for its
own M8/M9: a BARE `with('UserData')` eager load carries every `users` column -- `email` included --
into anything that serialises the row, and no `->email` grep and no behavioural case can see it
arrive. It is the spelling nobody thinks of, so the census enumerates the SAFE set and this proves
the census bites.

R13 IS A DECLARED SURVIVOR, measured rather than assumed. See its own note.

TWO OF THE SEVENTEEN SURVIVED THEIR FIRST RUN AND BOTH WERE GAPS IN THE TESTS RATHER THAN IN THE
CODE -- which is the whole reason this project runs a roster rather than trusting a green suite.

 * `R2c` -- reverting the reader's call site left the INVERTED PIN in the `GAP-335` file green,
   because the WRITER half had already moved that row off `user_id = 1`, so the operator's address
   could not come back for it whatever the reader did. The case claimed to measure both halves and
   measured one. It now seeds a LEGACY row that still carries 1, which is the population only the
   reader can contain.

 * `R7` -- dropping the shared predicate's store-creator limb left every reader case green, because
   for a MERCHANT store the two limbs agree (`creatorId()` is the owner's own id for a type-`admin`
   row). The limbs disagree on exactly one store: the PLATFORM's own, where `merchantTenantRoot()`
   answers null by design. The reader had no case there, so that limb could have been deleted
   silently; `test_the_control_the_operator_is_not_withheld_on_the_platforms_own_store` is that
   case, and it is a LOCKOUT control rather than a disclosure one.

THE TWO CALL SITES ARE BYTE-IDENTICAL APART FROM THEIR NEIGHBOURS, which is what makes each anchor
unique: `product_detail()` builds `user_image` from the relation and `product_detail_guest()` writes
a literal, so each anchor carries the two lines above the one it mutates. The harness asserts each
occurs EXACTLY ONCE before writing, so a reindentation or a rewrite of either loop is reported as
"NOT APPLIED, proves nothing" rather than silently measuring nothing.
"""

import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))

from mutate import Mutation, main  # noqa: E402

GUARD = 'app/Support/Commerce/ReviewTargetOwnership.php'
READER = 'app/Http/Controllers/Api/ApiController.php'
WRITER = 'app/Http/Controllers/TestimonialController.php'

TEST = 'tests/Feature/Security/Gap335R1ReviewAuthorDisclosureTest.php'
G335 = 'tests/Feature/Security/Gap335ReviewAuthorTenancyTest.php'
G244 = 'tests/Feature/Security/Gap244StorefrontProductPayloadTest.php'

# The authenticated door: its `user_image` comes off the relation.
DETAIL_HEAD = """                        $review_array[$key]['user_image'] = !empty($Review->UserData->profile_image) ? $Review->UserData->profile_image : 'public/assets/img/user_profile.webp';
                        $review_array[$key]['user_name'] = !empty($Review->UserData->name) ? $Review->UserData->name : '';
"""

# The guest twin: its `user_image` is a literal.
GUEST_HEAD = """                        $review_array[$key]['user_image'] = 'public/assets/img/user_profile.webp';
                        $review_array[$key]['user_name'] = !empty($Review->UserData->name) ? $Review->UserData->name : '';
"""

CALL = "                        $review_array[$key]['user_email'] = \\App\\Support\\Commerce\\ReviewTargetOwnership::authorEmailFor($Review);"

# What the line said before the fix, which is the mutation that matters most: it is the defect.
RAW_READ = "                        $review_array[$key]['user_email'] = !empty($Review->UserData->email) ? $Review->UserData->email : '';"

WRITE = "            $Testimonial->user_id = (int) \\Auth::id();"

MUTATIONS = [
    # ------------------------------------------------------------------ the two reader call sites
    Mutation(
        name='R1 product_detail goes back to reading the relation (THE DEFECT, restored)',
        path=READER,
        old=DETAIL_HEAD + CALL,
        new=DETAIL_HEAD + RAW_READ,
        test_file=TEST,
        filter='test_a_review_carrying_the_operators_id_discloses_no_address',
    ),
    Mutation(
        name='R2 product_detail_guest goes back to reading the relation (the twin, which drifts alone)',
        path=READER,
        old=GUEST_HEAD + CALL,
        new=GUEST_HEAD + RAW_READ,
        test_file=TEST,
        filter='test_a_review_carrying_the_operators_id_discloses_no_address',
    ),
    Mutation(
        name='R2b and the GAP-244 inverted known-bad must notice the same revert',
        path=READER,
        old=DETAIL_HEAD + CALL,
        new=DETAIL_HEAD + RAW_READ,
        test_file=G244,
        filter='test_a_default_user_id_no_longer_discloses_the_platform_operators_address',
    ),
    Mutation(
        name='R2c and so must the inverted pin in the GAP-335 file',
        path=READER,
        old=DETAIL_HEAD + CALL,
        new=DETAIL_HEAD + RAW_READ,
        test_file=G335,
        filter='test_a_panel_written_review_no_longer_discloses_the_platform_operator',
    ),
    Mutation(
        name='R3 the withheld value becomes NULL instead of the empty string (the breaking change)',
        path=READER,
        old=DETAIL_HEAD + CALL,
        new=DETAIL_HEAD + CALL[:-1] + " ?: null;",
        test_file=TEST,
        filter='test_the_key_is_present_and_a_string_for_every_review_at_both_doors',
    ),

    # ------------------------------------------------------- the reader's own limbs
    Mutation(
        name='R4 authorEmailFor computes the refusal and publishes anyway',
        path=GUARD,
        old="""        if (self::authorRefusalFor($store, $review->user_id) !== null) {
            return '';
        }""",
        new='        // the refusal is discarded',
        test_file=TEST,
        filter='test_a_review_naming_a_rival_merchant_discloses_no_address',
    ),
    Mutation(
        name='R5 authorEmailFor withholds everything, which no absence case can see',
        path=GUARD,
        old="        return empty($email) ? '' : (string) $email;",
        new="        return '';",
        test_file=TEST,
        filter='test_the_control_an_author_inside_the_reviews_own_store_is_still_disclosed',
    ),
    Mutation(
        name='R5b the store is taken from nowhere, so no author is ever inside it',
        path=GUARD,
        old="""        $store = ($storeId === false || $storeId <= 0)
            ? null
            : Store::withoutGlobalScopes()->whereKey($storeId)->first();""",
        new='        $store = null;',
        test_file=TEST,
        filter='test_the_control_an_author_inside_the_reviews_own_store_is_still_disclosed',
    ),

    # ------------------- the SHARED predicate's limbs, named by a READER case: this is the sharing
    Mutation(
        name='R6 the shared tenant limb is dropped -- the reader must notice, not only the writer',
        path=GUARD,
        old='        return UserPolicy::merchantTenantRoot($named) === $tenantRoot ? null : $message;',
        new='        return null;',
        test_file=TEST,
        filter='test_a_review_naming_a_rival_merchant_discloses_no_address',
    ),
    Mutation(
        name='R7 the shared store-creator limb is dropped -- the reader loses its own owner',
        path=GUARD,
        old="""        if ((int) $named->id === $tenantRoot) {
            return null;
        }""",
        new="        // the store's own creator is no longer admitted by id",
        test_file=TEST,
        filter='test_the_control_the_operator_is_not_withheld_on_the_platforms_own_store',
    ),
    Mutation(
        name='R8 the shared predicate can never refuse anything at all',
        path=GUARD,
        old="        $message = __('The selected reviewer is not a user of this store.');",
        new='        $message = null;',
        test_file=TEST,
        filter='test_a_review_carrying_the_operators_id_discloses_no_address',
    ),

    # ------------------------------------------------------------------ the panel writer
    Mutation(
        name='R9 the panel writer stops assigning the column (the migration default returns)',
        path=WRITER,
        old=WRITE,
        new='            // the column is left to its migration default of 1',
        test_file=TEST,
        filter='test_the_panel_writer_assigns_the_authenticated_principal',
    ),
    Mutation(
        name='R10 the panel writer takes the column from REQUEST INPUT',
        path=WRITER,
        old=WRITE,
        new='            $Testimonial->user_id = (int) $request->user_id;',
        test_file=TEST,
        filter='test_the_panel_writer_ignores_a_user_id_in_request_input',
    ),
    Mutation(
        name='R11 the panel writer records the tenant ROOT instead of the principal',
        path=WRITER,
        old=WRITE,
        new='            $Testimonial->user_id = (int) \\Auth::user()->creatorId();',
        test_file=TEST,
        filter='test_a_staff_members_panel_write_records_that_staff_member',
    ),
    Mutation(
        name='R11b the cast is dropped, which only the STRUCTURAL case can see',
        path=WRITER,
        old=WRITE,
        new='            $Testimonial->user_id = \\Auth::id();',
        test_file=TEST,
        filter='test_the_panel_writer_derives_the_column_from_auth_and_never_from_the_request',
    ),

    # ------------------------------------------- the census, which no behavioural case can stand in for
    Mutation(
        name="R12 landingpage's eager load becomes BARE, carrying every users column",
        path=READER,
        old="            'UserData:id,profile_image,name',",
        new="            'UserData',",
        test_file=TEST,
        filter='test_no_first_party_site_reads_an_address_off_the_review_author_relation',
    ),

    # ------------------------------------------------------------------ a DECLARED survivor
    Mutation(
        name='R13 the explicit empty-author check is removed (declared equivalent, see the note)',
        path=GUARD,
        old="""        if ($review === null || empty($review->user_id)) {
            return '';
        }""",
        new='        if ($review === null) { return \'\'; }',
        test_file=TEST,
        filter='test_an_author_that_names_nobody_discloses_no_address',
        expected='survives',
        # WHY IT SURVIVES, AND WHY IT IS KEPT RATHER THAN DELETED. `authorRefusalFor()` treats an
        # empty author as *no refusal* on purpose -- for the WRITER an absent `user_id` means
        # "leave the optional column alone" -- so with this check gone a review carrying `0` falls
        # through to `$review->UserData?->email`, and `hasOne` resolves no `users` row for 0, so the
        # answer is `''` either way. The check is therefore belt-and-braces TODAY and is written
        # explicitly because the equivalence rests on a relation's behaviour rather than on this
        # method's own logic: if `UserData` ever resolves something for 0 (a seeded row, a changed
        # relation), the explicit check is what keeps the answer right, and this entry going CAUGHT
        # is the signal that the argument no longer holds.
    ),
]

if __name__ == '__main__':
    sys.exit(main(MUTATIONS))
