<?php

/**
 * GAP-391 -- THE PER-METHOD AUTHORIZATION CENSUS OF THE `LandingPage` MODULE, COMMENT-STRIPPED.
 *
 * Every figure GAP-391 quotes about this module comes from here, so that a reader can re-derive them
 * instead of trusting a docblock. It is a script rather than a test for the reason CLAUDE.md gives:
 * it reads VENDORED source, which a module update is allowed to change, and a conditionally-skipped
 * or module-version-dependent test would break the declared outcome set. It takes no arguments.
 *
 * Precondition (stated, not assumed): `php` with the tokenizer extension and the module present at
 * `packages/workdo/LandingPage/src/Http/Controllers/`. It reads files; it touches no database, no
 * network and no application.
 *
 *   php tests/Support/Security/bin/census-landing-page-authorization.php
 *
 * COMMENTS ARE STRIPPED THROUGH `token_get_all()`, not by a regex. CLAUDE.md records eight occasions
 * where a census that read comments was satisfied -- or broken -- by prose about the thing it
 * measures, and this module's controllers are full of `//`-ed out permission checks
 * (`OwnerMenuController::updateMenuItem()`, `::deleteMenuItem()` and `::updateMenu()` each carry a
 * commented `isAbleTo` block). Counting those as gates would invert the finding exactly.
 *
 * WHAT A "GATE" IS HERE, AND WHY THE TWO BUCKETS ARE SEPARATE. A method is counted as GATED only if
 * it contains an operator test (`type == 'super admin'`) or a permission test (`isAbleTo`). A method
 * that merely RESOLVES the principal -- `Auth::user()->id` to stamp `created_by` -- is counted
 * separately as READS-PRINCIPAL, because it reads the session without deciding anything, and
 * collapsing the two is how a census of this shape would overstate the coverage. The third bucket is
 * the finding: no authorization reference of any kind.
 *
 * THE SHAPE IT EXPECTS is asserted at the end, in both directions, so that a module update which
 * ADDS a gate or REMOVES one makes this script fail rather than print a different number quietly.
 * A non-zero exit here is not a CI failure (nothing runs it in CI) -- it is an instruction to re-read
 * the module and the GAP-391 row together.
 */

$root = dirname(__DIR__, 4);
$dir = $root . '/packages/workdo/LandingPage/src/Http/Controllers';

if (! is_dir($dir)) {
    fwrite(STDERR, "REFUSED: {$dir} is not present.\n");
    exit(2);
}

/** The spellings that DECIDE. Order matters only for reporting: operator first, as the codebase does. */
const OPERATOR_MARKERS = ["type == 'super admin'", 'type == "super admin"', "type === 'super admin'"];
const PERMISSION_MARKERS = ['isAbleTo', 'authorize(', 'Gate::', 'can('];

/** The spellings that merely READ the principal. Not a decision. */
const PRINCIPAL_MARKERS = ['Auth::user', 'auth()->user', '\\Auth::user'];

/** @return string the file's source with every comment replaced by blank lines of the same height */
function sourceWithoutComments(string $path): string
{
    $out = '';

    foreach (token_get_all((string) file_get_contents($path)) as $token) {
        if (is_array($token)) {
            if ($token[0] === T_COMMENT || $token[0] === T_DOC_COMMENT) {
                $out .= str_repeat("\n", substr_count($token[1], "\n"));

                continue;
            }

            $out .= $token[1];

            continue;
        }

        $out .= $token;
    }

    return $out;
}

/** @return array<string, string> method name => the line it is declared on, in declaration order */
function methodBodies(string $source): array
{
    $lines = explode("\n", $source);
    $starts = [];

    foreach ($lines as $i => $line) {
        if (preg_match('/function\s+(\w+)\s*\(/', $line, $m) === 1) {
            $starts[] = [$i, $m[1]];
        }
    }

    $bodies = [];
    $n = count($starts);

    for ($k = 0; $k < $n; $k++) {
        [$from, $name] = $starts[$k];
        $to = $k + 1 < $n ? $starts[$k + 1][0] : count($lines);
        $bodies[$name] = implode("\n", array_slice($lines, $from, $to - $from));
    }

    return $bodies;
}

$files = glob($dir . '/*.php') ?: [];
sort($files);

$totals = ['controllers' => 0, 'methods' => 0, 'operator' => 0, 'permission' => 0, 'principal' => 0, 'none' => 0];
$ungatedListings = [];
$rows = [];

foreach ($files as $file) {
    $controller = basename($file, '.php');
    $source = sourceWithoutComments($file);
    $bodies = methodBodies($source);

    $totals['controllers']++;
    $perController = ['operator' => [], 'permission' => [], 'principal' => [], 'none' => 0];

    foreach ($bodies as $method => $body) {
        $totals['methods']++;

        $isOperator = false;
        foreach (OPERATOR_MARKERS as $marker) {
            $isOperator = $isOperator || str_contains($body, $marker);
        }

        $isPermission = false;
        foreach (PERMISSION_MARKERS as $marker) {
            $isPermission = $isPermission || str_contains($body, $marker);
        }

        $readsPrincipal = false;
        foreach (PRINCIPAL_MARKERS as $marker) {
            $readsPrincipal = $readsPrincipal || str_contains($body, $marker);
        }

        if ($isOperator) {
            $totals['operator']++;
            $perController['operator'][] = $method;
        } elseif ($isPermission) {
            $totals['permission']++;
            $perController['permission'][] = $method;
        } elseif ($readsPrincipal) {
            $totals['principal']++;
            $perController['principal'][] = $method;
        } else {
            $totals['none']++;
            $perController['none']++;
        }
    }

    $gates = count($perController['operator']) + count($perController['permission']);

    if ($gates === 0 && $bodies !== []) {
        $ungatedListings[] = $controller;
    }

    $rows[] = [$controller, count($bodies), $gates, count($perController['principal']), $perController['none'],
        implode(', ', array_merge($perController['operator'], $perController['permission']))];
}

printf("%-28s %7s %6s %10s %6s  %s\n", 'CONTROLLER', 'METHODS', 'GATES', 'PRINCIPAL', 'NONE', 'THE GATED METHODS');

foreach ($rows as [$controller, $methods, $gates, $principal, $none, $gated]) {
    printf("%-28s %7d %6d %10d %6d  %s\n", $controller, $methods, $gates, $principal, $none, $gated);
}

echo "\n";
printf("controllers                                  %d\n", $totals['controllers']);
printf("methods                                      %d\n", $totals['methods']);
printf("  gated on the OPERATOR (type super admin)   %d\n", $totals['operator']);
printf("  gated on a PERMISSION                      %d\n", $totals['permission']);
printf("  read the principal but decide nothing      %d\n", $totals['principal']);
printf("  NO authorization reference at all          %d\n", $totals['none']);
printf("controllers with no gate anywhere            %d  (%s)\n", count($ungatedListings), implode(', ', $ungatedListings) ?: 'none');

/*
 * THE EXPECTED SHAPE, measured 2026-11-30. Floors and exact values are chosen per figure: the three
 * that GAP-391 reasons from are exact, and the ones a harmless refactor could move are not.
 */
$expected = [
    'controllers' => [19, 'exact'],
    'operator' => [13, 'exact'],        // 12 index() + LandingPageController::seoView()
    'permission' => [13, 'exact'],      // 5 index() + MarketPlaceController's eight *index() readers
    'principal' => [2, 'exact'],        // OwnerMenuController::store() and ::manageOwnermenu()
    'none' => [150, 'floor'],           // 197 when written; a floor, because this is the finding's size
];

$disagreements = [];

foreach ($expected as $key => [$value, $kind]) {
    $actual = $totals[$key];

    if ($kind === 'exact' ? $actual !== $value : $actual < $value) {
        $disagreements[] = "{$key}: expected {$kind} {$value}, measured {$actual}";
    }
}

if ($ungatedListings !== ['PixelController']) {
    $disagreements[] = 'controllers with no gate: expected exactly [PixelController] (it has no routed '
        . 'method), measured [' . implode(', ', $ungatedListings) . ']';
}

echo "\n";

if ($disagreements !== []) {
    fwrite(STDERR, "THE MODULE'S SHAPE HAS CHANGED since GAP-391 was measured:\n  "
        . implode("\n  ", $disagreements)
        . "\n\nRe-read the module and the GAP-391 row together. If a gate was ADDED, the manifest keys may "
        . "now be belt-and-braces rather than the only control, which is fine but should be said. If one "
        . "was REMOVED, say so. Do not edit the figures above without re-reading the methods.\n");
    exit(1);
}

echo "The shape matches what GAP-391 measured: 18 of 19 controllers gate their listing method and "
    . "nothing else, PixelController gates nothing and routes nothing, and "
    . $totals['none'] . " methods carry no authorization reference at all.\n";
exit(0);
