#!/usr/bin/env python3
"""
MUTATION PROOF FOR `MKT-001`(f) — the two Phase 05 capabilities are drawn in a zone.

Run from the repository root:
  python3 tests/Support/bin/mutate-mkt001f-menu-zone-coverage.py

M1 IS THE REVERT, which is this project's rule rather than the vendored skill's: after the fix,
put the defect back and confirm the test fails again. The other four protect the instrument,
because every one of them would leave it green while measuring something else.

  M1  `customer_segments` leaves the zone map      -> the placement case must red (the revert)
  M2  the map names an entry nothing registers     -> the stray case must red
  M3  the parse stops filtering on `parent => null`-> the placement case must red (children flood in)
  M4  the config misstates how many it covers      -> the figure case must red
  M5  the `add([...])` parse stops matching        -> the reachability case must red

M3 IS THE ONE WORTH READING. The registry is *top-level* entries, and the listener registers 74
`add([...])` blocks of which 23 are top-level. Without the parent filter the test would compare 50
CHILDREN against a map that places only parents and report a zone gap for every one of them -- a
red test for the wrong reason, which is as bad as a green one for the wrong reason. The filter is
what makes the subject set the right set, and M3 is what proves it is applied.
"""

from __future__ import annotations

import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))

from mutate import Mutation, run  # noqa: E402

CONFIG = 'config/merchant-navigation.php'
TEST = 'tests/Unit/Navigation/MenuZoneCoverageTest.php'

MUTATIONS = [
    Mutation(
        name='MKT001f/M1 customer_segments leaves the zone map (the revert)',
        path=CONFIG,
        old="'items' => ['marketing', 'reports', 'customer_segments', 'recovery_queue'],",
        new="'items' => ['marketing', 'reports', 'recovery_queue'],",
        test_file=TEST,
        filter='test_every_registered_top_level_entry_is_placed_in_a_zone',
    ),
    Mutation(
        name='MKT001f/M2 the map names an entry nothing registers',
        path=CONFIG,
        old="'items' => ['marketing', 'reports', 'customer_segments', 'recovery_queue'],",
        new="'items' => ['marketing', 'reports', 'customer_segments', 'recovery_queue', 'customer_segment'],",
        test_file=TEST,
        filter='test_the_zone_map_names_nothing_that_is_not_registered',
    ),
    Mutation(
        name='MKT001f/M3 the parse stops filtering on parent => null',
        path=TEST,
        old="            if (preg_match('/\\'parent\\'\\s*=>\\s*null/', $block) !== 1) {\n                continue;\n            }\n\n",
        new='',
        test_file=TEST,
        filter='test_every_registered_top_level_entry_is_placed_in_a_zone',
    ),
    Mutation(
        name='MKT001f/M4 the config misstates how many entries it covers',
        path=CONFIG,
        old='| each may register its own top-level entry; the map below covers the 23 that',
        new='| each may register its own top-level entry; the map below covers the 21 that',
        test_file=TEST,
        filter='test_the_config_states_how_many_entries_it_covers',
    ),
    Mutation(
        name='MKT001f/M5 the add([...]) parse stops matching',
        path=TEST,
        old="        preg_match_all('/add\\(\\s*\\[(.*?)\\]\\s*\\)\\s*;/s', $stripped, $blocks);",
        new="        preg_match_all('/addItem\\(\\s*\\[(.*?)\\]\\s*\\)\\s*;/s', $stripped, $blocks);",
        test_file=TEST,
        filter='test_the_registry_is_really_being_read',
    ),
]

if __name__ == '__main__':
    sys.exit(run(MUTATIONS))
