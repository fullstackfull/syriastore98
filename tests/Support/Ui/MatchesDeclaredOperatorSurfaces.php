<?php

namespace Tests\Support\Ui;

/**
 * DOES A DECLARED CONTRAST SURFACE COVER THIS ROUTE'S URI? — ONE MATCHER, TWO CENSUSES.
 * =================================================================================================
 *
 * `tests/Support/bin/measure-superadmin-premium-live.cjs` declares its surfaces with the route
 * parameters already FILLED IN (`/platform/stores/1`, `/platform/incidents/1`), because the harness
 * drives a real browser and a browser cannot fetch `/platform/stores/{store}`. Two censuses compare
 * that list with the booted route table, which spells the same screens with PLACEHOLDERS, so both
 * need the same question answered: *is this route's uri covered by some declared surface?*
 *
 * THEY HAD TWO ANSWERS AND ONE OF THEM WAS WRONG. `OperatorContrastSurfaceCensusTest` compares
 * segment by segment and is pinned by mutation
 * (`::test_the_matcher_distinguishes_segment_values_and_parameters`, four cases added *after* a
 * count-only matcher survived). `OperatorContrastSurfacesStayMeasuredTest` normalised with
 * `preg_replace('#/\d+$#', '/{x}', …)` — a TRAILING NUMERIC segment and nothing else — which:
 *
 *   - cannot match `/platform/site-content/home` against `/platform/site-content/{page}`, and that
 *     route is declared `NOT_A_PAGE` as *"the same editor as the measured …/home, parameterised"*,
 *     a true sentence standing in for a matcher that could not see the pair; and
 *   - cannot match a non-trailing parameter or a non-numeric filled value at all, so
 *     `SUPPORT-004`'s `/platform/support-console/{grant}/{slice}` read as undeclared while four of
 *     its surfaces were on the list.
 *
 * That is CLAUDE.md's own rule arriving twice over: *"a second copy of a brace walk is the same
 * hazard as a second copy of a figure"*, and a normaliser keyed on one spelling of a parameter is a
 * dangerous-spellings list where a safe set belongs. The matcher lives here once; the mutation
 * cases in the Feature census pin THIS code, so neither census can drift from the other.
 *
 * THE RULE, STATED: a surface covers a route uri when they have the SAME NUMBER OF SEGMENTS and
 * every segment of the route uri either is a parameter (`{…}`, which the list filled with a fixture
 * value) or matches the surface's segment exactly. A parameter therefore matches one segment and
 * never changes what the segments around it must be — the property the mutation cases exist to keep.
 */
trait MatchesDeclaredOperatorSurfaces
{
    /**
     * @param  string  $routeUri  a uri as the ROUTER spells it, with or without a leading slash
     *                            (`platform/stores/{store}`)
     * @param  array<int, string>  $declared  surfaces as the HARNESS spells them, parameters filled
     *                                        (`/platform/stores/1`); a `#fragment` is dropped
     */
    protected function surfaceCoversRouteUri(string $routeUri, array $declared): bool
    {
        $routeSegments = explode('/', trim($routeUri, '/'));

        foreach ($declared as $surface) {
            /* A Tier C entry is `/users#create` — a modal reached from `/users`. Its own parent is
               separately on the list, so the fragment part is dropped for matching. */
            $surface = explode('#', $surface)[0];
            $surfaceSegments = explode('/', trim($surface, '/'));

            if (count($surfaceSegments) !== count($routeSegments)) {
                continue;
            }

            $matches = true;

            foreach ($routeSegments as $i => $segment) {
                if (str_starts_with($segment, '{')) {
                    continue;       // the list filled it with a fixture value
                }

                if ($segment !== $surfaceSegments[$i]) {
                    $matches = false;
                    break;
                }
            }

            if ($matches) {
                return true;
            }
        }

        return false;
    }
}
