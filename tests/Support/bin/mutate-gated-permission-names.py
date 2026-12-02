#!/usr/bin/env python3
"""
MUTATION PROOF FOR THE WIDENED GATED-PERMISSION-NAME RATCHET.

Run from the repository root:
  python3 tests/Support/bin/mutate-gated-permission-names.py

THE PROPERTY HOLDS ON THE CURRENT TREE -- 173 gated names, 0 seeded by nobody -- so a passing run
says nothing on its own about whether this file would notice the defect it is written for. Each
mutation below stages one real failure mode, and M1 is the historical one restated: a one-character
typo in a `@permission` directive hid the Login Enable/Disable control from every principal while
`DashboardPermissionNamesTest` existed and passed, because that view was in its eight and the rest
of the tree was not.

  M1  a first-party view gates on a misspelled name -> the seeded case must red
  M2  a gate spelling leaves the detector           -> the detector case must red
  M3  a module-only name leaves the declaration     -> the declared-set case must red
  M4  a declared name points at the wrong module    -> the declared-set case must red
  M5  the module seeders are not read at all        -> the seeded case must red
  M6  the views leave the scanned subject set       -> the reachability case must red

M5 AND M6 ARE THE TWO THAT PROVE THE SUBJECT SET. M5 removes the module half of the allowlist, so
the ten legitimately module-seeded names would read as unseeded -- which is what a narrower
allowlist would have reported as ten findings. M6 removes every Blade from the scan, which is how
this class of ratchet silently shrinks: `@permission` is the dominant spelling in the views and a
controller-only walk would still pass the property while covering a fraction of it.

M6 SURVIVED ITS FIRST RUN, AND THE TEST WAS WHAT NEEDED FIXING -- recorded here rather than left
as a weakened mutation, which is this project's rule: when a mutation survives, ask what input
would make the two behaviours disagree. `app/` alone carries more than the 150-name floor, so
dropping every Blade left the reachability case green while the scan covered a fraction of the
gates. The case now counts gate SITES per kind of file and additionally names one permission gated
only in a Blade (`product export`) and one gated only in `app/` (`Delete Products`), because a
per-kind count alone would still pass against the wrong tree.
"""

from __future__ import annotations

import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))

from mutate import Mutation, run  # noqa: E402

TEST = 'tests/Unit/Security/GatedPermissionNamesAreSeededTest.php'
VIEW = 'resources/views/dashboard.blade.php'

MUTATIONS = [
    Mutation(
        name='PERMNAMES/M1 a first-party view gates on a misspelled name',
        path=VIEW,
        old="        @permission('Manage Order')",
        new="        @permission('Mange Order')",
        test_file=TEST,
        filter='test_every_gated_permission_name_is_created_by_some_seeder',
    ),
    Mutation(
        name='PERMNAMES/M2 a gate spelling leaves the detector',
        path=TEST,
        old="            '/@permission\\(\\s*\\'([^\\']+)\\'/',\n",
        new='',
        test_file=TEST,
        filter='test_the_detector_finds_every_spelling_it_claims_to_read',
    ),
    Mutation(
        name='PERMNAMES/M3 a module-only name leaves the declaration',
        path=TEST,
        old="        'product export' => 'ImportExport',\n",
        new='',
        test_file=TEST,
        filter='test_the_module_only_set_is_exactly_what_is_declared',
    ),
    Mutation(
        name='PERMNAMES/M4 a declared name points at the wrong module',
        path=TEST,
        old="        'hubspot manage' => 'HubSpot',",
        new="        'hubspot manage' => 'ImportExport',",
        test_file=TEST,
        filter='test_the_module_only_set_is_exactly_what_is_declared',
    ),
    Mutation(
        name='PERMNAMES/M5 the module seeders are not read at all',
        path=TEST,
        old="            glob($this->root().'/packages/workdo/*/src/database/seeders/*.php') ?: [],\n            glob($this->root().'/packages/workdo/*/src/Database/Seeders/*.php') ?: [],",
        new='            [],',
        test_file=TEST,
        filter='test_every_gated_permission_name_is_created_by_some_seeder',
    ),
    Mutation(
        name='PERMNAMES/M6 the views leave the scanned subject set',
        path=TEST,
        old="            array_map(fn (string $p): array => [$p, true], $this->filesUnder('resources/views', '.blade.php')),",
        new='            [],',
        test_file=TEST,
        filter='test_the_scan_really_reaches_the_application',
    ),
]

if __name__ == '__main__':
    sys.exit(run(MUTATIONS))
