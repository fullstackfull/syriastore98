#!/usr/bin/env python3
r"""
THE OPERATOR'S LEGITIMATE PATH THROUGH THE STORE-IDENTITY DOOR — fixture, not door.

`StoreAdministrationAuthorizationTest::test_the_platform_operator_can_still_administer_a_store`
went RED on the integrated tree, and its own failure message invites the wrong response:
*"someone will revert the whole change."*

MEASURED INSTEAD. `P2.5-K-04` (owner, 2026-11-30) added a PERMISSION limb to
`StorePolicy::administerIdentity()`: `isAbleTo('Edit User')` is asked BEFORE operator status. That
costs a real operator nothing, because `Utility::addNewData()` grants `Edit User` to the role named
`super admin` and runs on every successful login. But `makePlatformAdmin()` builds a `User` with
`type => 'super admin'` and NO ROLE, and `actingAs()` is not a login — so the fixture's operator
held no permissions and the door refused them correctly. The door was right; the fixture was eleven
days out of date.

FIVE MUTATIONS. The first is the project's revert-and-confirm; the rest exist because a fixture
repair is the easiest place in the world to make a test pass for the wrong reason.

  1. the fixture reverted to `makePlatformAdmin()` -> the case must fail again, which is what says
     the repair was load-bearing rather than cosmetic.
  2. the fixture's PREMISE assertion removed and the grant broken in the same breath -> the case
     must still fail, and at the DOOR rather than at the premise. If this survived, the premise
     would be decoration.
  3. the role left unattached, so the grant lands on a role nobody holds -> must fail. This is the
     half that is easy to get wrong: `addNewData()` grants to the ROLE, and `isAbleTo()` reads the
     actor's roles.
  4. the policy's PERMISSION limb removed -> `P25K04StoreIdentityPolicyTest` must catch it. Without
     this, a "fixture fix" could be hiding the limb going dead.
  5 and 5b. the policy's OPERATOR limb removed, measured against TWO files, because the first
     answer was wrong and the correction is the useful part. It is CAUGHT by
     `P25K04StoreIdentityPolicyTest::test_a_permission_holding_non_operator_may_not` and it
     SURVIVES against the file this change repaired -- so 5b is declared rather than left as an
     unexplained survivor.
     WHY IT SURVIVES THERE: that file's merchant and staff fixtures hold no `Edit User`, so limb 1
     refuses them first and limb 2 is never reached. The refusals in the repaired file are
     therefore evidence about the PERMISSION limb, not about operator status -- which is worth
     knowing before anyone reads them as proof that the door is operator-only.
     AND IT IS NOT A HOLE: `Edit User` is a permission the policy's own test calls "one every
     merchant can grant", so a merchant who granted it to themselves would pass limb 1 and limb 2
     is the only thing left. That limb is pinned, just not here.

Run from the repository root:
  python3 tests/Support/bin/mutate-store-identity-operator-fixture.py
"""

import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, run  # noqa: E402

TEST = 'tests/Feature/Security/StoreAdministrationAuthorizationTest.php'
POLICY = 'app/Policies/StorePolicy.php'
POLICY_TEST = 'tests/Unit/Security/P25K04StoreIdentityPolicyTest.php'

LEGITIMATE = 'test_the_platform_operator_can_still_administer_a_store'

MUTATIONS = [
    Mutation(
        name='1. the fixture reverted to makePlatformAdmin(), which holds no role',
        path=TEST,
        old='        $operator = $this->operatorAsProductionProvisionsOne();',
        new='        $operator = $this->makePlatformAdmin();',
        test_file=TEST,
        filter=LEGITIMATE,
    ),
    Mutation(
        name='2. the grant is broken AND the premise assertion is gone, so the failure must '
             'arrive at the door instead of at the premise',
        path=TEST,
        old="        $this->actingAs(User::find($operator->id));\n        \\App\\Models\\Utility::addNewData();",
        new="        $this->actingAs(User::find($operator->id));",
        test_file=TEST,
        filter=LEGITIMATE,
    ),
    Mutation(
        name='3. the role is created but never attached, so the grant lands on a role nobody holds',
        path=TEST,
        old="        $operator->addRole($role->name);\n        $operator->flushCache();",
        new="        $operator->flushCache();",
        test_file=TEST,
        filter=LEGITIMATE,
    ),
    Mutation(
        name="4. the policy's PERMISSION limb is removed -- the policy's own test must catch it",
        path=POLICY,
        old="        if (! $actor->isAbleTo(self::PERMISSION)) {\n            return false;\n        }",
        new="        if (false) {\n            return false;\n        }",
        test_file=POLICY_TEST,
        filter='test_an_operator_without_edit_user_may_not',
    ),
    Mutation(
        name="5. the policy's OPERATOR limb is removed -- the repaired file's refusals must catch it",
        path=POLICY,
        old="        return $actor->type == 'super admin';",
        new="        return true;",
        test_file=POLICY_TEST,
        filter='test_a_permission_holding_non_operator_may_not',
    ),
    Mutation(
        name="5b. the policy's OPERATOR limb removed, measured against the file this change "
             'repaired -- A DECLARED SURVIVOR, and the reason is worth more than the mutation',
        path=POLICY,
        old="        return $actor->type == 'super admin';",
        new="        return true;",
        test_file=TEST,
        filter='test_a_merchant_cannot_rewrite_another_tenants_store_or_its_owners_email',
        expected='survives',
    ),
]

if __name__ == '__main__':
    sys.exit(run(MUTATIONS))
