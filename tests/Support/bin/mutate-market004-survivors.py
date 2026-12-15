#!/usr/bin/env python3
"""
MARKET-004 — THE THREE NAMED MUTATION SURVIVORS, RE-RUN AND DISPOSITIONED.

`PHASE-06-MARKETPLACE-FINDINGS.md` §9 records 39 mutations, 36 caught and THREE SURVIVORS, which is
the whole reason that requirement sits at IMPLEMENTED - VERIFICATION INCOMPLETE. §7 item 5 names two
of them in `Utility::BuyMoreTheme()` and the third as "one unreachable branch in
`PackageDeclaration::declaredPermissions()`".

WHAT THIS SCRIPT ESTABLISHES, and it is three different answers rather than one:

  1 + 2. THE TWO `BuyMoreTheme()` GUARDS ARE EACH OUTPUT-EQUIVALENT TO THEIR OWN ABSENCE, so each
     still survives ALONE, and that is now a measured fact rather than an open question -- the
     reasoning is in `AddonCatalogueSurvivesTheVendorFeedTest
     ::test_a_scalar_payload_is_absorbed_by_the_guard_and_the_catch_together`'s docblock. The two
     are left in this file as EXPECTED survivors, with their equivalence stated, because deleting
     them would lose the record.

  3. THE COMBINED MUTATION IS CAUGHT. Remove the `is_array($json)` guard AND narrow the catch to
     `\\Exception` and the `\\Error` escapes the method -- HTTP 500 on three operator screens. That
     pair is what "defence in depth" meant, and it is now asserted instead of asserted-to-be-true.

  4. THE THIRD SURVIVOR IS CLOSED OUTRIGHT. The branch is NOT unreachable: a broken symbolic link
     named `*.php` is matched by `glob()` and makes `file_get_contents()` return `false`, and an
     uploaded zip can carry one. Three mutations bite on it.

Run from the repository root:  python3 tests/Support/bin/mutate-market004-survivors.py
"""

import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, run  # noqa: E402

UTILITY = 'app/Models/Utility.php'
DECLARATION = 'app/Support/Modules/PackageDeclaration.php'
CATALOGUE = 'tests/Feature/Marketplace/AddonCatalogueSurvivesTheVendorFeedTest.php'
DECL_TEST = 'tests/Unit/Modules/PackageDeclarationTest.php'

GUARD = "            if (! is_array($json)) {\n                return $empty;\n            }"
CATCH = "        } catch (\\Throwable $e) {\n            return $empty;\n        }"

MUTATIONS = [
    # ---------------------------------------------------------------------------------------------
    # The pair, mutated TOGETHER. This is the one that has to be caught, and it is the whole
    # disposition of survivors 1 and 2: individually redundant, jointly load-bearing.
    # ---------------------------------------------------------------------------------------------
    Mutation(
        name='BOTH BuyMoreTheme guards go at once, so an \\Error escapes to three operator screens',
        path=UTILITY,
        old=(
            "            if (! is_array($json)) {\n"
            "                return $empty;\n"
            "            }\n"
            "\n"
            "            foreach (array_keys($empty) as $key) {\n"
            "                $json[$key] = isset($json[$key]) && is_array($json[$key]) ? $json[$key] : [];\n"
            "            }\n"
            "\n"
            "            return $json;\n"
            "        } catch (\\Throwable $e) {"
        ),
        new=(
            "            foreach (array_keys($empty) as $key) {\n"
            "                $json[$key] = isset($json[$key]) && is_array($json[$key]) ? $json[$key] : [];\n"
            "            }\n"
            "\n"
            "            return $json;\n"
            "        } catch (\\Exception $e) {"
        ),
        test_file=CATALOGUE,
        filter='test_nothing_the_vendor_can_send_escapes_the_catalogue_reader',
    ),
    Mutation(
        name='the same pair, measured on the case that asserts the empty shape rather than no throw',
        path=UTILITY,
        old=(
            "            if (! is_array($json)) {\n"
            "                return $empty;\n"
            "            }\n"
            "\n"
            "            foreach (array_keys($empty) as $key) {\n"
            "                $json[$key] = isset($json[$key]) && is_array($json[$key]) ? $json[$key] : [];\n"
            "            }\n"
            "\n"
            "            return $json;\n"
            "        } catch (\\Throwable $e) {"
        ),
        new=(
            "            foreach (array_keys($empty) as $key) {\n"
            "                $json[$key] = isset($json[$key]) && is_array($json[$key]) ? $json[$key] : [];\n"
            "            }\n"
            "\n"
            "            return $json;\n"
            "        } catch (\\Exception $e) {"
        ),
        test_file=CATALOGUE,
        filter='test_a_scalar_payload_is_absorbed_by_the_guard_and_the_catch_together',
    ),

    # ---------------------------------------------------------------------------------------------
    # Survivor 3, closed. Three ways to break the unreadable-seeder branch, each caught.
    # ---------------------------------------------------------------------------------------------
    Mutation(
        name='declaredPermissions() treats an unreadable seeder as one that declared nothing',
        path=DECLARATION,
        old="            $source = @file_get_contents($seeder);\n\n            if ($source === false) {\n                continue;\n            }\n\n            $read = true;",
        new="            $source = (string) @file_get_contents($seeder);\n\n            $read = true;",
        test_file=DECL_TEST,
        filter='test_a_seeder_that_cannot_be_read_is_not_a_seeder_that_declared_nothing',
    ),
    Mutation(
        name='declaredPermissions() abandons the package on the first unreadable seeder',
        path=DECLARATION,
        old="            if ($source === false) {\n                continue;\n            }\n\n            $read = true;",
        new="            if ($source === false) {\n                return null;\n            }\n\n            $read = true;",
        test_file=DECL_TEST,
        filter='test_an_unreadable_seeder_does_not_hide_a_readable_one_beside_it',
    ),
    Mutation(
        name='declaredRoleDependencies() abandons the package on the first unreadable seeder',
        path=DECLARATION,
        old="            $source = @file_get_contents($seeder);\n\n            if ($source === false) {\n                continue;\n            }\n\n            /*\n             * THE COMMENT TOKENS ARE DROPPED",
        new="            $source = @file_get_contents($seeder);\n\n            if ($source === false) {\n                return [];\n            }\n\n            /*\n             * THE COMMENT TOKENS ARE DROPPED",
        test_file=DECL_TEST,
        filter='test_an_unreadable_seeder_declares_no_role_dependency_and_does_not_abort_the_read',
    ),
]

# -------------------------------------------------------------------------------------------------
# DECLARED, MEASURED, EXPECTED SURVIVORS — recorded here rather than run, because a script that
# prints a survivor on every clean run teaches its reader to ignore survivors.
#
# Each of these two, applied ALONE, leaves the suite green, and the reason is equivalence rather
# than a missing test:
#
#   * `is_array($json)` removed on its own: `$json[$key] = ...` against a string, `true` or a
#     number raises an `\Error` that the `\Throwable` catch returns `$empty` from, and against
#     `null` the assignment auto-vivifies an array that EQUALS `$empty`. No assertion about the
#     return value can distinguish the two versions.
#   * the catch narrowed on its own: with the guard in place nothing in the `try` throws at all --
#     `file_get_contents` is `@`-suppressed, `json_decode` throws only with `JSON_THROW_ON_ERROR`,
#     and `stream_context_create` does not throw -- so the catch's TYPE is unreachable.
#
# The mutations above are the pair, which is not equivalent and is caught.
# -------------------------------------------------------------------------------------------------

if __name__ == '__main__':
    sys.exit(run(MUTATIONS))
