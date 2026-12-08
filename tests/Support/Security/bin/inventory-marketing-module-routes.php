#!/usr/bin/env php
<?php

/**
 * P05-09 -- the authenticated-route inventory of Campaigns, Marketing and BoostSales, as a table or
 * as JSON.
 *
 *   php tests/Support/Security/bin/inventory-marketing-module-routes.php            # the table
 *   php tests/Support/Security/bin/inventory-marketing-module-routes.php --json     # the rows
 *   php tests/Support/Security/bin/inventory-marketing-module-routes.php --open     # residuals only
 *
 * WHY A SCRIPT. The suite is structurally blind to module routes (no WorkDo module loads unless a
 * test inserts an `add_on_managers` row) and loading them in-process pollutes the process-global
 * Composer ClassLoader for every later test. This reads the table from the EXISTING census --
 * tests/Support/Security/bin/route-census.php, which boots its own throwaway application on sqlite
 * :memory: and loads all 70 modules through the production loader -- rather than enumerating routes
 * itself: a file-reading census credits middleware that a later declaration for the same method+URI
 * silently dropped.
 *
 * THE JOIN IS NOT WRITTEN HERE EITHER. `App\Support\Modules\VendoredMarketingRouteInventory::classify()`
 * is the one copy, shared with tests/Feature/Security/VendoredMarketingRouteInventoryTest, because a
 * second copy of a scanner is the same hazard as a second copy of a figure.
 *
 * Precondition (stated, not assumed): `php` with pdo_sqlite, and nothing else -- no database, no
 * network. Exit 0 whatever it finds: it is an inventory, not a gate. The gate is the test.
 */

$root = dirname(__DIR__, 4);

require $root . '/vendor/autoload.php';

use App\Support\ModuleRouteManifest;
use App\Support\Modules\VendoredMarketingRouteInventory as Inventory;

$census = $root . '/tests/Support/Security/bin/route-census.php';
$out = [];
$code = 0;

exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($census) . ' 2>&1', $out, $code);

if ($code !== 0) {
    fwrite(STDERR, "route-census.php failed (exit {$code}):\n" . substr(implode("\n", $out), 0, 1000) . "\n");
    exit(2);
}

$json = json_decode(implode("\n", $out), true);

if (! is_array($json) || ! isset($json['routes'])) {
    fwrite(STDERR, "route-census.php did not print JSON:\n" . substr(implode("\n", $out), 0, 600) . "\n");
    exit(2);
}

if ($json['load_failures'] !== []) {
    fwrite(STDERR, "A module failed to load, so the table is partial: " . implode('; ', $json['load_failures']) . "\n");
    exit(2);
}

$rows = Inventory::classify($json['routes'], ModuleRouteManifest::ADMINISTRATIVE, ModuleRouteManifest::ANONYMOUS_BY_DESIGN);

if (in_array('--json', $argv, true)) {
    echo json_encode($rows, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), "\n";
    exit(0);
}

$onlyOpen = in_array('--open', $argv, true);
$totals = [];

foreach (Inventory::MODULES as $module) {
    $totals[$module] = ['routed' => 0, 'route_auth' => 0, 'auth' => 0, 'gated' => 0, 'plan' => 0, 'principal' => 0, 'undeclared' => 0, 'residual' => 0];
}

foreach ($rows as $row) {
    $t = &$totals[$row['module']];
    $t['routed']++;
    $t['route_auth'] += $row['route_authenticated'] ? 1 : 0;
    $t['auth'] += $row['authenticated'] ? 1 : 0;
    $t['gated'] += $row['ownership_gated'] ? 1 : 0;
    $t['plan'] += $row['plan_checked'] ? 1 : 0;
    $t['principal'] += $row['disposition'] === 'principal' ? 1 : 0;
    $t['undeclared'] += $row['disposition'] === null ? 1 : 0;
    $t['residual'] += $row['disposition'] === 'residual' ? 1 : 0;
    unset($t);
}

printf("%-12s %7s %11s %6s %6s %5s %10s %10s %9s\n", 'module', 'routed', 'route-auth', 'auth', 'gated', 'plan', 'principal', 'undeclared', 'residual');

foreach ($totals as $module => $t) {
    printf("%-12s %7d %11d %6d %6d %5d %10d %10d %9d\n", $module, $t['routed'], $t['route_auth'], $t['auth'], $t['gated'], $t['plan'], $t['principal'], $t['undeclared'], $t['residual']);
}

echo "\n'auth' counts a route-level authentication middleware OR a ModuleRouteManifest rule (the host guard requires an auth('web') user).\n";
echo "'gated' counts an OWNERSHIP rule or a named host guard; bare `auth` is not one. 'undeclared' is the gate's bite.\n\n";

foreach ($rows as $row) {
    if ($onlyOpen && ! in_array($row['disposition'], [null, 'residual'], true)) {
        continue;
    }

    printf(
        "[%-10s] %-7s %-46s %-11s %s %s %s\n",
        $row['module'],
        $row['authenticated'] ? 'auth' : 'ANON',
        $row['key'],
        $row['disposition'] ?? 'UNDECLARED',
        $row['ownership_gated'] ? 'gated' : '-----',
        $row['plan_checked'] ? 'plan' : '----',
        $row['rule'] ?? ($row['category'] !== null ? 'by-design:' . $row['category'] : '')
    );
}

exit(0);
