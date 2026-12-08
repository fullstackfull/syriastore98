#!/usr/bin/env python3
r"""
MUTATION PROOF for the rewritten `unserialize()` census -- in both of the directions a rewrite that
makes a census find LESS has to be proved in.

WHAT WAS WRONG. `UnserializeInAppNamesItsAllowedClassesTest` found its calls with a regex over the
source with comments stripped, and reported `app/Support/Modules/VendoredMarketingRouteInventory.php`
as an unrestricted call. That file holds ZERO `unserialize` name tokens: the one textual occurrence
is inside a single-quoted string in the inventory's data table, a note about a VENDORED handler.
Comment stripping is the documented fix for the census-reads-its-own-prose trap and it cannot reach
this, because the prose is DATA. The census now classifies tokens.

WHY A REWRITE THAT NARROWS A SECURITY CENSUS NEEDS FOUR MUTATIONS, NOT ONE.

  1/2. IT MUST STILL CATCH A REAL UNRESTRICTED CALL. Both real call sites in `app/` lose their
       `allowed_classes` argument, one at a time. These are the mutations that say the census still
       does its job rather than having been quietened.

  3.   IT MUST STILL READ THE SPELLING THE OLD REGEX CAUGHT. `\unserialize(` is
       `T_NAME_FULLY_QUALIFIED` on PHP 8.3, NOT `T_STRING` -- so the obvious tokeniser rewrite
       ("count T_STRING tokens") silently DROPS a fully-qualified call that the old regex matched,
       which would be a narrowing in exactly the direction that matters. Removing that token type
       from the classifier must redden the fixture case.

  4.   AND PROSE MUST STILL BE UNABLE TO MOVE IT -- declared `expected='survives'`, which is the
       whole point. A string literal naming an UNRESTRICTED call is added to a real file in `app/`,
       and the census must not notice. The harness checks a
       declared survivor in both directions: if a later change makes prose count again, this is
       reported as DECLARED SURVIVOR NOW CAUGHT rather than passing quietly. A mutation that is
       expected to be caught could not express this claim at all.

The prose spellings a `str_contains`-style classifier would read -- comment, line comment, doc
comment, single- and double-quoted data -- are pinned by name inside the test's own fixture case,
which is where a fixture belongs rather than under `app/`, where it would be a true finding about a
file that exists only to be a fixture.

Run from the repository root:
  python3 tests/Support/bin/mutate-g1-unserialize-census-reads-code-not-prose.py
"""

import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, run  # noqa: E402

TEST = 'tests/Unit/Security/UnserializeInAppNamesItsAllowedClassesTest.php'
ENCRYPTER = 'app/Support/Security/ObjectFreeEncrypter.php'
SETTINGS = 'app/Http/Controllers/SettingController.php'

CENSUS = 'test_every_unserialize_call_in_app_names_the_classes_it_may_build'
FIXTURE = 'test_the_scan_reads_calls_and_not_prose_about_them'

MUTATIONS = [
    # ---- 1/2: a real call loses its restriction ------------------------------------------------
    Mutation(
        name="the encrypter's own call stops restricting classes",
        path=ENCRYPTER,
        old="return unserialize($decrypted, ['allowed_classes' => false]);",
        new='return unserialize($decrypted);',
        test_file=TEST,
        filter=CENSUS,
    ),
    Mutation(
        name='the ip-api.com call stops restricting classes',
        path=SETTINGS,
        old="@unserialize(file_get_contents('http://ip-api.com/php/'.$ip), ['allowed_classes' => false])",
        new="@unserialize(file_get_contents('http://ip-api.com/php/'.$ip))",
        test_file=TEST,
        filter=CENSUS,
    ),

    # ---- 3: the classifier narrows to T_STRING and drops `\unserialize(` ------------------------
    Mutation(
        name='the classifier stops recognising a fully-qualified `\\unserialize(` call',
        path=TEST,
        old='T_NAME_FULLY_QUALIFIED,',
        new='',
        test_file=TEST,
        filter=FIXTURE,
    ),

    # ---- 4: prose cannot move it, and that is DECLARED -----------------------------------------
    #
    # ANCHORED ON THE ENCRYPTER, NOT ON THE INVENTORY NOTE THAT TRIGGERED THE FAILURE, and the
    # reason is a live one rather than a preference. A concurrent lane closed the same red by
    # REWORDING that note -- the other of the two available repairs -- so an anchor quoting its
    # text would stop occurring the moment either change merged, and the harness would report
    # "anchor appears 0 times -- NOT APPLIED, proves nothing" as a fresh red at integration. A
    # mutation that adds its OWN string literal to a file nothing else in this area touches cannot
    # be de-anchored by anybody's rewording, and it makes the same claim about the same tree.
    #
    # AND THE PROSE DELIBERATELY DOES NOT CONTAIN `allowed_classes`. If it did, a census that HAD
    # read the string literal would have found a restricted call and survived too -- the two
    # readings would agree and the mutation could not tell them apart, which is the trap the
    # project skill records as "the test cannot tell the two readings apart". As written, a census
    # that read it would flag an UNRESTRICTED call and be CAUGHT, so survival means one thing only.
    Mutation(
        name='a string literal naming an unrestricted call is added to app/ (prose must not count)',
        path=ENCRYPTER,
        old="return unserialize($decrypted, ['allowed_classes' => false]);",
        new="$proseAboutThisCall = 'this class exists because unserialize($bytes) builds any class';\n"
            "\n"
            "        return unserialize($decrypted, ['allowed_classes' => false]);",
        test_file=TEST,
        filter=CENSUS,
        expected='survives',
    ),
]

if __name__ == '__main__':
    sys.exit(run(MUTATIONS))
