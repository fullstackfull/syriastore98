#!/usr/bin/env python3
"""
MUTATION PROOF FOR P02-G5 — the collapsed rail becomes the EMPLOYEE's preference.

Run from the repository root:  python3 tests/Support/bin/mutate-p02g5-workspace-rail.py

Five decisions were made and each one is removed here on its own, because they protect different
things and a run that applied several at once could not tell which control was doing the work:

  M1  the employee id leaves the session key   -> the second-employee case must red
  M2  the store id leaves the session key      -> the cross-store case must red
  M3  the layout reads the DEVICE first        -> the ordering case must red
  M4  an explicit 'expanded' is not stored     -> the third-state case must red
  M5  the value vocabulary accepts anything    -> the refusal case must red

M1 is the one worth reading. A session is already per-login and this codebase's logout really does
call `session()->invalidate()`, so the shared terminal is closed by that alone -- which means a
test of the second employee could pass while testing the LOGOUT HANDLER rather than this service.
Putting the employee id in the key makes the property hold by construction, and M1 is what proves
the test is watching the key and not the handler. The logout behaviour is asserted separately, as
a premise, so if it ever changes the suite says which half went.
"""

from __future__ import annotations

import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))

from mutate import Mutation, run  # noqa: E402

SERVICE = 'app/Services/WorkspacePreferences.php'
LAYOUT = 'resources/views/layouts/app.blade.php'
TEST = 'tests/Feature/Merchant/WorkspaceRailPreferenceTest.php'

MUTATIONS = [
    Mutation(
        name='P02G5/M1 the employee id leaves the session key',
        path=SERVICE,
        old="        return 'ss.workspace.' . $userId . '.' . $storeId . '.' . $name;",
        new="        return 'ss.workspace.' . $storeId . '.' . $name;",
        test_file=TEST,
        filter='test_a_second_employee_does_not_inherit_the_first_employees_rail',
    ),
    Mutation(
        name='P02G5/M2 the store id leaves the session key',
        path=SERVICE,
        old="        return 'ss.workspace.' . $userId . '.' . $storeId . '.' . $name;",
        new="        return 'ss.workspace.' . $userId . '.' . $name;",
        test_file=TEST,
        filter='test_the_preference_does_not_follow_the_employee_across_stores',
    ),
    Mutation(
        name='P02G5/M3 the layout reads the device before the session',
        path=LAYOUT,
        old="""            var rail = document.body.getAttribute('data-ss-rail') || null;

            if (rail === null) {
                try { rail = localStorage.getItem('ss-nav-rail'); } catch (e) {}
            }""",
        new="""            var rail = null;

            try { rail = localStorage.getItem('ss-nav-rail'); } catch (e) {}

            if (rail === null) {
                rail = document.body.getAttribute('data-ss-rail') || null;
            }""",
        test_file=TEST,
        filter='test_the_bootstrap_reads_the_session_before_the_device',
    ),
    Mutation(
        name="P02G5/M4 an explicit 'expanded' is treated as no preference",
        path=SERVICE,
        old="        session()->put($this->key($name, $userId, $storeId), $value);",
        new="        if ($value !== 'expanded') { session()->put($this->key($name, $userId, $storeId), $value); }",
        test_file=TEST,
        filter='test_an_expanded_rail_is_stored_rather_than_treated_as_no_preference',
    ),
    Mutation(
        name='P02G5/M5 the value vocabulary accepts anything',
        path=SERVICE,
        old="""        if (! array_key_exists($name, self::VOCABULARY)
            || ! in_array($value, self::VOCABULARY[$name], true)
        ) {
            return self::REFUSED;
        }""",
        new="""        if (! array_key_exists($name, self::VOCABULARY)) {
            return self::REFUSED;
        }""",
        test_file=TEST,
        filter='test_a_value_outside_the_vocabulary_is_refused',
    ),
]

if __name__ == '__main__':
    sys.exit(run(MUTATIONS))
