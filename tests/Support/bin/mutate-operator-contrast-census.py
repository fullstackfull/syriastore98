#!/usr/bin/env python3
"""
`OperatorContrastSurfaceCensusTest` — does it actually catch the drift it exists for?

The census guards against an operator screen that no contrast harness knows about. That drift has
happened twice across seven workstreams and was found by accident both times, so the ONE thing
this group has to establish is that the census fires by itself. It also has to establish that the
census cannot pass vacuously, because the hole it replaces was exactly that: `--surfaces` with an
unknown name filtered to the empty set and the harness printed PASS.
"""
import sys
sys.path.insert(0, 'tests/Support/bin')
from mutate import Mutation, run

H = 'tests/Support/bin/measure-superadmin-premium-live.cjs'
T = 'tests/Feature/Ui/OperatorContrastSurfaceCensusTest.php'

mutations = [
    # THE WHOLE POINT: a surface leaves the harness list and the census must say so by itself.
    Mutation(
        'a surface is dropped from the harness list',
        H,
        "  ['/platform/stores', 'resources/views/superadmin/store_360_index.blade.php'],\n",
        "",
        T, 'test_every_operator_screen_is_measured_or_declared_not_a_surface'),

    # The parameterised detail screen -- the shape the sidebar census deliberately cannot cover.
    Mutation(
        'the parameterised Store 360 detail surface is dropped',
        H,
        "  ['/platform/stores/1', 'resources/views/superadmin/store_360.blade.php'],\n",
        "",
        T, 'test_every_operator_screen_is_measured_or_declared_not_a_surface'),

    # The incident DETAIL page the census itself found. Its index stays, so this is the
    # "the list looks complete because the index is on it" shape.
    Mutation(
        'the incident detail surface is dropped while its index stays',
        H,
        "  ['/platform/incidents/1', 'resources/views/superadmin/platform_incidents/show.blade.php'],\n",
        "",
        T, 'test_every_operator_screen_is_measured_or_declared_not_a_surface'),

    # VACUITY, BOTH HALVES. The parse premise must refuse an empty read...
    Mutation(
        'the parse reads nothing',
        T,
        "        return array_values(array_unique($matches[1]));",
        "        return [];",
        T, 'test_premise_the_parse_agrees_with_the_harnesss_own_reading'),

    # ...and so must the route premise.
    Mutation(
        'the route census finds nothing',
        T,
        "            if (! $carries) {\n                continue;\n            }",
        "            if (true) {\n                continue;\n            }",
        T, 'test_premise_the_route_census_finds_the_operator_screens'),

    # THE MATCHER'S STRICTNESS, AND THE FILTER IS THE DEDICATED CASE RATHER THAN THE CENSUS.
    # Against the census this mutation SURVIVED: every operator route currently has SOME declared
    # surface of the same segment count, so a count-only matcher reports nothing missing and the
    # census reads clean while guarding nothing. That is why
    # `test_the_matcher_distinguishes_segment_values_and_parameters` exists -- it supplies the two
    # same-length-different-screen inputs the route table does not happen to provide.
    Mutation(
        'the matcher ignores segment values',
        T,
        "                if ($segment !== $surfaceSegments[$i]) {\n                    $matches = false;\n                    break;\n                }",
        "                if (false) {\n                    $matches = false;\n                    break;\n                }",
        T, 'test_the_matcher_distinguishes_segment_values_and_parameters'),

    # And the other direction: a route parameter must still be satisfied by a filled id, or every
    # parameterised operator screen reads as unmeasured and the census cries wolf.
    Mutation(
        'the matcher stops accepting a filled route parameter',
        T,
        "                if (str_starts_with($segment, '{')) {\n                    continue;       // the list filled it with a fixture id\n                }",
        "                if (false) {\n                    continue;       // the list filled it with a fixture id\n                }",
        T, 'test_the_matcher_distinguishes_segment_values_and_parameters'),

    # A declared exception that no longer names a live route must be reported, not inherited by
    # whatever route takes that uri next.
    Mutation(
        'a declared exception names a route that does not exist',
        T,
        "        'zid/{storeId}/webhooks' => 'The same closure shape as zid/{storeId}/orders above, '",
        "        'zid/{storeId}/webhook-subscriptions' => 'The same closure shape as zid/{storeId}/orders above, '",
        T, 'test_every_declared_exception_still_names_a_live_operator_route'),

    # The second category must be honoured -- if it is ignored the docs preview reappears as a
    # finding, which is the false positive it exists to classify.
    Mutation(
        'the not-the-admin-chrome category is ignored',
        T,
        "            if (array_key_exists($uri, self::NOT_THE_ADMIN_CHROME)) {\n                continue;\n            }",
        "            if (false) {\n                continue;\n            }",
        T, 'test_every_operator_screen_is_measured_or_declared_not_a_surface'),
]

if __name__ == '__main__':
    sys.exit(run(mutations))
