#!/usr/bin/env python3
"""
MARKET-002 — MUTATIONS FOR THE WIDENED PERMISSION REVIEW INPUT.

`declaredPermissions()` was keyed on one spelling, `$permissions`, while the vendored tree uses six
— one of them a typo, `$companyPermissiom`. It saw 114 of 173 declared names and answered `[]` for
ten modules, which in this class's contract means *"a seeder was read and declared nothing"*. The
review record therefore said `Marketing` asks for no permissions when it asks for 23.

The union key replaced it: a variable is a permission list when its NAME looks like one **or** it is
`foreach`ed with a `Permission::` call inside the loop.

THE FIRST THING THIS SCRIPT ESTABLISHED WAS THAT MY OWN CLAIM ABOUT IT WAS WRONG. I wrote that
each half of the union was load-bearing, and that dropping the use half would lose `Helpdesk` and
`SidebarCustomization`. Removing the use half SURVIVED. Re-measured:

    union of both keys : 173 names
    NAME key alone     : 173   <- the widened `permissio` pattern closes the whole gap on its own
    USE key alone       : 168   <- misses Campaigns (2) and GoogleAuthentication (3)

because `permissio` matches `$superadminPermissions`, `$companyPermissiom`,
`$superadmin_permissions` and `$company_permissions` as well — the typo is in the SUFFIX. That was
true of the OLD narrow `$permission(s)` pattern and is false of the widened one, and the mutation is
what found it.

SO THE HALVES ARE INDIVIDUALLY REDUNDANT AND JOINTLY NOT — the same shape as `BuyMoreTheme`'s two
guards. Narrowing the name pattern back to one spelling ALSO survives on its own, because the use
half then covers what it lost, and the totals coincide at exactly 173. **The catchable mutation is
the PAIR**, and the two single-half mutations are recorded below as measured expected survivors
rather than run.

  1. THE PAIR: the name pattern narrowed back to one spelling AND the use half removed — the
     shipped defect, restored in full.
  2. The `Permission::` test in the use half dropped, so every foreach'd array becomes a
     "permission list" — the opposite error, inventing names a package never asked for.
  3. Comments no longer stripped, so prose about a permission array becomes one.
  4. The `null`-versus-`[]` contract collapsed, which is what makes a miss dangerous rather than
     merely incomplete.
  5. The reach of each half, which the census now pins, is itself mutated so that the
     "defence in depth" claim cannot quietly become false.

Run from the repository root:
  python3 tests/Support/bin/mutate-market002-permission-reader.py
"""

import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, run  # noqa: E402

READER = 'app/Support/Modules/PackageDeclaration.php'
CENSUS = 'tests/Unit/Modules/VendoredSeederPermissionCensusTest.php'
UNIT = 'tests/Unit/Modules/PackageDeclarationTest.php'

AGREES = 'test_the_reader_finds_exactly_what_the_tree_declares_module_by_module'
TEN = 'test_the_ten_modules_the_old_spelling_key_missed_are_read_now'
HALVES = 'test_each_half_of_the_union_reaches_exactly_what_was_measured'

BY_NAME = (
    "        if (preg_match_all('/\\$(\\w*[Pp]ermissio\\w*)\\s*=\\s*\\[/', $code, $byName)) {\n"
    "            foreach ($byName[1] as $variable) {\n"
    "                $variables[$variable] = true;\n"
    "            }\n"
    "        }"
)

BY_USE = (
    "        if (preg_match_all('/foreach\\s*\\(\\s*\\$(\\w+)\\s+as\\s+[^)]*\\)\\s*\\{?(.{0,900})/s', $code, $byUse, PREG_SET_ORDER)) {\n"
    "            foreach ($byUse as $hit) {\n"
    "                if (str_contains($hit[2], 'Permission::')) {\n"
    "                    $variables[$hit[1]] = true;\n"
    "                }\n"
    "            }\n"
    "        }"
)

MUTATIONS = [
    # ONE ANCHOR SPANNING BOTH HALVES. The first form of this mutation changed only the name
    # pattern and SURVIVED -- correctly, because the use half then covers what it lost and the
    # totals coincide at exactly 173. The harness applies one edit per mutation, so a pair has to
    # be expressed as a single anchor, exactly as the `BuyMoreTheme` pair was.
    Mutation(
        name='THE SHIPPED DEFECT RESTORED IN FULL: one spelling AND no use half',
        path=READER,
        old=BY_NAME + "\n\n        /* (b) used as one: foreach'ed with a `Permission::` call inside the loop. */\n" + BY_USE,
        new="        if (preg_match_all('/\\$(permissions?)\\s*=\\s*\\[/', $code, $byName)) {\n"
            "            foreach ($byName[1] as $variable) {\n"
            "                $variables[$variable] = true;\n"
            "            }\n"
            "        }",
        test_file=CENSUS,
        filter=AGREES,
    ),
    Mutation(
        name='the name half is removed, so only the use half remains (loses 5 names)',
        path=READER,
        old=BY_NAME,
        new='        /* name half removed */',
        test_file=CENSUS,
        filter=TEN,
    ),
    Mutation(
        name='the use half stops asking whether the loop touches Permission:: (invents names)',
        path=READER,
        old="                if (str_contains($hit[2], 'Permission::')) {",
        new='                if (true) {',
        test_file=CENSUS,
        filter=AGREES,
    ),
    Mutation(
        name='comments are no longer stripped, so prose about a permission array becomes one',
        path=READER,
        old="                if ($token[0] === T_COMMENT || $token[0] === T_DOC_COMMENT) {\n                    $code .= ' ';\n\n                    continue;\n                }",
        new='                /* comments kept */',
        test_file='tests/Feature/Modules/ModuleSeedGuardTest.php',
        filter='test_a_commented_out_role_lookup_is_not_a_dependency',
    ),
    Mutation(
        name='the null-versus-empty contract collapses, so "could not read" reads as "declares none"',
        path=READER,
        old='        if (! $read) {\n            return null;\n        }',
        new='        if (false) {\n            return null;\n        }',
        test_file=UNIT,
        # NOT `test_the_widening_preserves_the_null_versus_empty_distinction`, whose null case is a
        # DIRECTORY WITH NO SEEDERS -- that returns null from the earlier `$seeders === []` guard,
        # so the `$read` branch this mutates is never reached and the mutation survived. The case
        # that drives THIS branch is the broken-symlink one: a directory whose only seeder exists
        # and cannot be read.
        filter='test_a_seeder_that_cannot_be_read_is_not_a_seeder_that_declared_nothing',
    ),
]

# -------------------------------------------------------------------------------------------------
# A DECLARED, MEASURED, EXPECTED SURVIVOR — recorded rather than run.
#
# Removing the USE half alone leaves every figure unchanged, because the widened NAME pattern
# reaches all 173 names on its own (measured above). It is defence in depth against an array named
# outside `permissio` — `$abilities`, `$caps` — which does not exist in the tree today. The PAIR
# above is the mutation that bites, and
# `VendoredSeederPermissionCensusTest::test_each_half_of_the_union_reaches_exactly_what_was_measured`
# pins the 173/168 split in both directions, so the redundancy cannot silently become load-bearing
# and the sufficiency cannot silently lapse.
#
# It is left out of the run rather than listed as a survivor, because a run that prints one every
# time trains its reader to ignore survivors.
# -------------------------------------------------------------------------------------------------

if __name__ == '__main__':
    sys.exit(run(MUTATIONS))
