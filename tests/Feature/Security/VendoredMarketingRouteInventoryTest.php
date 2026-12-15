<?php

namespace Tests\Feature\Security;

use App\Support\ModuleRouteManifest;
use App\Support\Modules\VendoredMarketingRouteInventory as Inventory;
use PHPUnit\Framework\TestCase;

/**
 * P05-09 -- THE GATE OVER THE AUTHENTICATED-ROUTE INVENTORY OF THE THREE MARKETING MODULES.
 *
 * `RouteCensusGateTest` judges module routes with NO authentication and returns early on the rest
 * (`unclassified()` skips `$row['authenticated']`), which is why Marketing's 62 authenticated routes
 * were never read. This judges EVERY route of `Campaigns`, `Marketing` and `BoostSales` -- 168 --
 * against `App\Support\Modules\VendoredMarketingRouteInventory`:
 *
 *   - every handler a route reaches must carry a declared disposition. An undeclared one fails the
 *     build, so a module update that adds a handler is read rather than shipped;
 *   - the declared set must be exactly the routed set, so a stale entry cannot pre-classify a
 *     future route that reuses the key, and a rename cannot make the gate pass vacuously;
 *   - a handler declared `guarded` must really be ownership-gated on EVERY route that reaches it --
 *     a classification nothing enforces is a promise nothing keeps;
 *   - the per-module route and plan-check counts must match the table, in BOTH directions;
 *   - NON-VACUITY: the census must have loaded the modules and found the routes.
 *
 * It extends the plain PHPUnit TestCase for the same reason `RouteCensusGateTest` does: it needs no
 * application and must not touch the process-global state the others share.
 */
final class VendoredMarketingRouteInventoryTest extends TestCase
{
    private const MODULE_FLOOR = 70;
    private const ROUTE_FLOOR = 2500;

    private static ?array $census = null;

    private function census(): array
    {
        if (self::$census === null) {
            $root = dirname(__DIR__, 3);
            $out = [];
            $code = 0;
            exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/tests/Support/Security/bin/route-census.php') . ' 2>&1', $out, $code);
            $json = json_decode(implode("\n", $out), true);

            $this->assertSame(0, $code, 'route-census.php failed: ' . substr(implode("\n", $out), 0, 600));
            $this->assertIsArray($json, 'route-census.php did not print JSON: ' . substr(implode("\n", $out), 0, 300));

            self::$census = $json;
        }

        return self::$census;
    }

    /** @return array<int,array<string,mixed>> */
    private function rows(): array
    {
        return Inventory::classify($this->census()['routes'], ModuleRouteManifest::ADMINISTRATIVE, ModuleRouteManifest::ANONYMOUS_BY_DESIGN);
    }

    public function test_the_census_really_loaded_every_module_and_found_the_three_modules_routes(): void
    {
        $census = $this->census();

        $this->assertSame([], $census['load_failures'], 'A module failed to load; the inventory would be judging a partial table.');
        $this->assertGreaterThanOrEqual(self::MODULE_FLOOR, $census['modules']);
        $this->assertGreaterThanOrEqual(self::ROUTE_FLOOR, count($census['routes']));
        $this->assertNotSame([], $this->rows(), 'The three modules contributed no routes at all, so every assertion below would pass vacuously.');
    }

    /**
     * THE RECOGNITION AXIS, CLOSED ON ITS BLIND SPOT: A ROUTE WHOSE HANDLER IS A **CLOSURE**.
     *
     * `classify()` takes a route for one of these modules when `route-census.php` says so, and the
     * census derives that from `^Workdo\<Module>\` in the **action name**. A closure's action name is
     * the string `Closure`, so a route the module declares with one reads as a HOST route and is in
     * neither this inventory nor `RouteCensusGateTest`'s module set -- the census-failure class
     * `CLAUDE.md` §3 names, arriving on the one spelling nobody thought of, which is "no spelling".
     *
     * Each of the three modules declares exactly one, in `src/routes/api.php`, and all three are
     * AUTHENTICATED -- so `unclassified()` skipped them too. Recognised here by the file the closure
     * is DEFINED IN, which is exact and cannot be renamed into or out of coverage silently, and
     * keyed on `METHOD uri` because a closure has no method name to key on.
     *
     * BOTH DIRECTIONS, same as the controller half: a new closure route of these modules fails the
     * build until somebody reads it, and a declared one that no longer exists must be removed.
     */
    public function test_every_closure_route_these_modules_declare_carries_a_declared_disposition(): void
    {
        $routed = Inventory::closureRoutes($this->census()['routes']);

        $this->assertNotSame([], $routed,
            'No closure route of these three modules was found. Either the modules stopped declaring them -- in which '
            . 'case CLOSURE_HANDLERS must be emptied in the same change -- or `route-census.php` stopped reporting '
            . '`action_file`, which would make this case pass vacuously for ever.');

        $declared = Inventory::CLOSURE_HANDLERS;
        ksort($routed);
        ksort($declared);

        $this->assertSame(array_keys($declared), array_keys($routed),
            "The closure routes these three modules declare are no longer the declared set. READ each new one and add it "
            . "to App\\Support\\Modules\\VendoredMarketingRouteInventory::CLOSURE_HANDLERS; remove any that is gone:\n  routed: "
            . implode(', ', array_keys($routed)) . "\n  declared: " . implode(', ', array_keys($declared)));

        foreach ($routed as $key => $row) {
            $this->assertSame($declared[$key][0], $row['module'],
                "{$key}: the declaring module changed, so the disposition was written about a different module's route.");

            $this->assertContains($declared[$key][1], Inventory::DISPOSITIONS, "{$key} has an unknown disposition.");
            $this->assertGreaterThan(20, strlen((string) ($declared[$key][2] ?? '')), "{$key}'s note says too little to be a reading of the handler.");

            // Every one of them is authenticated, which is WHY the anonymous-route census never read them.
            $this->assertTrue($row['authenticated'], "{$key} is no longer authenticated; it is now an anonymous module route and belongs in ModuleRouteManifest.");
        }
    }

    /**
     * BOTH DIRECTIONS. A module update that adds or removes a route of these three is a red build
     * naming the delta, not a silent change in what the inventory claims to cover.
     */
    public function test_the_route_and_authentication_totals_are_the_measured_ones(): void
    {
        $measured = [];

        foreach ($this->rows() as $row) {
            $measured[$row['module']]['routed'] = ($measured[$row['module']]['routed'] ?? 0) + 1;
            $measured[$row['module']]['route_authenticated'] = ($measured[$row['module']]['route_authenticated'] ?? 0) + ($row['route_authenticated'] ? 1 : 0);
        }

        ksort($measured);

        $declared = Inventory::ROUTED;
        ksort($declared);

        $this->assertSame($declared, $measured,
            "The booted route table no longer matches App\\Support\\Modules\\VendoredMarketingRouteInventory::ROUTED. "
            . 'Re-read the routes that moved and update the table and the document together; do not just change the numbers.');
    }

    /** THE BITE: every handler a route reaches is declared, and nothing is declared that no route reaches. */
    public function test_every_handler_a_route_reaches_carries_a_declared_disposition(): void
    {
        $routed = [];

        foreach ($this->rows() as $row) {
            $routed[$row['action']] = $row['module'];
        }

        ksort($routed);
        $declared = Inventory::HANDLERS;
        ksort($declared);

        $undeclared = array_diff_key($routed, $declared);
        $stale = array_diff_key($declared, $routed);

        $this->assertSame([], $undeclared,
            "Handlers of Campaigns/Marketing/BoostSales that no disposition accounts for. READ EACH ONE and add it to "
            . "App\\Support\\Modules\\VendoredMarketingRouteInventory::HANDLERS -- nothing may be inferred from its middleware, uri or name:\n"
            . implode("\n", array_map(fn ($a, $m) => "  [{$m}] {$a}", array_keys($undeclared), $undeclared)));

        $this->assertSame([], array_keys($stale),
            'Declared handlers that no route reaches. Remove them: a stale entry pre-classifies a future route that reuses the key, '
            . 'which is exactly what let the authenticated routes go unread in the first place.');
    }

    public function test_every_disposition_is_one_of_the_declared_kinds_and_carries_a_note(): void
    {
        foreach (Inventory::HANDLERS as $action => $entry) {
            $this->assertIsArray($entry, "{$action}: the entry is not a [disposition, note] pair.");
            $this->assertContains($entry[0] ?? null, Inventory::DISPOSITIONS, "{$action} has an unknown disposition.");
            $this->assertIsString($entry[1] ?? null, "{$action} has no note.");
            $this->assertGreaterThan(20, strlen((string) $entry[1]), "{$action}'s note says too little to be a reading of the handler.");
        }
    }

    /**
     * A `guarded` disposition is a claim about a rule, so the rule must be on EVERY route of that
     * handler. The project's own measured failure here is a classification whose guard was not on
     * the route at all (`RouteCensusGateTest::test_the_guard_is_really_on_every_route_it_is_supposed_to_protect`).
     */
    public function test_every_handler_declared_guarded_is_ownership_gated_on_every_route_that_reaches_it(): void
    {
        $ungated = [];

        foreach ($this->rows() as $row) {
            if ($row['disposition'] === 'guarded' && ! $row['ownership_gated']) {
                $ungated[] = $row['key'] . '  (' . $row['action'] . ', rule: ' . ($row['rule'] ?? 'NONE') . ')';
            }
        }

        $this->assertSame([], $ungated,
            "These routes reach a handler the inventory declares `guarded` and carry no ownership rule, so the disposition is a promise "
            . "nothing keeps (bare `auth` is not an ownership rule -- it admits every signed-in user of every tenant):\n" . implode("\n", $ungated));

        // NON-VACUITY: there must BE guarded routes, or the loop above proves nothing.
        $guarded = array_filter($this->rows(), fn ($r) => $r['disposition'] === 'guarded');
        $this->assertGreaterThanOrEqual(40, count($guarded), 'Suspiciously few routes are declared guarded; the join may have stopped matching.');
    }

    /** `auth` must never read as an ownership rule: that reading is the defect in most of this set. */
    public function test_bare_auth_is_not_an_ownership_rule(): void
    {
        $this->assertFalse(Inventory::isOwnershipRule('auth'));
        $this->assertFalse(Inventory::isOwnershipRule(null));
        $this->assertTrue(Inventory::isOwnershipRule('operator'));
        $this->assertTrue(Inventory::isOwnershipRule('store-row:stores:id'));
        $this->assertTrue(Inventory::isOwnershipRule('tenant-store:store_id'));
        $this->assertTrue(Inventory::isOwnershipRule('owner:campaign'));
        $this->assertTrue(Inventory::isOwnershipRule('settings:store'));

        // P1-SEC-97's rule type, and it needs its own entry: `tenant-store-slug:` does NOT start with
        // `tenant-store:` (the thirteenth byte is `-`, not `:`), so the prefix list would have read it
        // as unknown -- i.e. as NOT an ownership rule -- and the inventory would have reported the
        // consent route ungated while the guard was enforcing it.
        $this->assertTrue(Inventory::isOwnershipRule('tenant-store-slug:slug'));
    }

    /**
     * P1-SEC-97, ASSERTED BY ROUTE because the handler's disposition cannot carry it.
     *
     * `StoreController@cardCookieConsent` stays `residual` -- it `unserialize()`s a plaintext
     * `http://ip-api.com` response, which is P1-SEC-77 (d) and the owner's -- so
     * `test_every_handler_declared_guarded_is_ownership_gated_on_every_route_that_reaches_it` does
     * not look at it, and dropping it to `guarded` to get that assertion would take the open
     * unserialize off the printed residual list. The project's rule is never to silence a residual by
     * deleting its entry, so the ownership half is asserted here instead, keyed on the uri.
     */
    public function test_the_consent_route_carries_the_slug_ownership_rule(): void
    {
        $consent = array_values(array_filter(
            $this->rows(),
            fn ($r) => str_ends_with((string) $r['action'], 'StoreController@cardCookieConsent')
        ));

        $this->assertNotSame([], $consent,
            'The cookie-consent route is no longer in the booted table for these modules, so P1-SEC-97\'s '
            . 'rule is asserting nothing. If the module dropped the route, remove this case WITH the rule.');

        foreach ($consent as $row) {
            $this->assertSame('tenant-store-slug:slug', $row['rule'],
                $row['key'] . ': the cookie-consent route no longer carries P1-SEC-97\'s rule, so an entitled '
                . "merchant can drive ANOTHER TENANT's GDPR consent log again. Rule: " . ($row['rule'] ?? 'NONE'));
            $this->assertTrue($row['ownership_gated'],
                $row['key'] . ': the rule is declared but the inventory does not read it as an ownership rule.');
        }
    }

    /**
     * The plan-check counts, in both directions, and a reason for every module that has any.
     *
     * The P05-09 row carried "none of BoostSales' 11 routes carries the plan check" and "45 of
     * Campaigns' 81 sit outside its gated group" as bare numbers. These are those numbers, measured
     * and each with a disposition attached.
     */
    public function test_the_plan_unchecked_counts_are_the_measured_ones_and_every_one_has_a_reason(): void
    {
        $measured = [];

        foreach ($this->rows() as $row) {
            $measured[$row['module']] = ($measured[$row['module']] ?? 0) + ($row['plan_checked'] ? 0 : 1);
        }

        $measured = array_filter($measured);
        ksort($measured);

        $declared = array_map(fn ($e) => $e['count'], Inventory::PLAN_UNCHECKED);
        ksort($declared);

        $this->assertSame($declared, $measured,
            'The plan-unchecked route counts no longer match VendoredMarketingRouteInventory::PLAN_UNCHECKED. '
            . 'A route that LOST its plan check is the case to read before changing the number.');

        foreach (Inventory::PLAN_UNCHECKED as $module => $entry) {
            $this->assertGreaterThan(120, strlen($entry['why']), "{$module}: the plan-check disposition says too little.");
        }
    }

    /**
     * Residuals are printed, not hidden. A `residual` is READ and open; the note must name why and
     * whose it is, so the count cannot quietly grow.
     */
    public function test_every_residual_names_its_owner_and_there_is_exactly_one(): void
    {
        $residuals = array_filter(Inventory::HANDLERS, fn ($e) => $e[0] === 'residual');

        $this->assertCount(1, $residuals,
            'The number of open residuals in this inventory has changed. Each is a handler that was read, is not '
            . "principal-derived and is not guarded here; a new one needs a security-queue id before this number moves:\n"
            . implode("\n", array_keys($residuals)));

        foreach ($residuals as $action => $entry) {
            $this->assertMatchesRegularExpression('/P1-SEC-\d+|owner|D-N\d+/', $entry[1],
                "{$action}: a residual must name the queue id, the owner decision or the owner it sits with.");
        }
    }

    /**
     * THE GATE'S OWN BITE, on a synthetic table, because the real one passes by construction and a
     * gate that cannot be shown to fail is not evidence.
     */
    public function test_the_gate_fails_on_a_new_undeclared_handler_and_on_a_guarded_claim_with_no_rule(): void
    {
        $row = fn (string $action, bool $auth, ?string $rule) => [
            'method' => 'POST', 'uri' => 'fake/thing', 'action' => $action, 'module' => 'Marketing',
            'name' => null, 'authenticated' => $auth,
            'middleware' => ['App\\Http\\Middleware\\PlanModuleCheck:Marketing'],
        ];

        $rows = Inventory::classify([
            $row('Workdo\\Marketing\\app\\Http\\Controllers\\StoreController@brandNewHandler', true, null),
            $row('Workdo\\Marketing\\app\\Http\\Controllers\\StoreController@updateData', true, null),
            // a host route and another module's: neither belongs to this inventory
            ['method' => 'GET', 'uri' => 'dashboard', 'action' => 'App\\Http\\Controllers\\HomeController@index', 'module' => null, 'name' => null, 'authenticated' => true, 'middleware' => []],
            ['method' => 'GET', 'uri' => 'helpdesk', 'action' => 'Workdo\\Helpdesk\\X@y', 'module' => 'Helpdesk', 'name' => null, 'authenticated' => true, 'middleware' => []],
        ], [], []);

        $this->assertCount(2, $rows, 'classify() must take exactly the three modules\' routes.');

        $this->assertNull($rows[0]['disposition'], 'A handler with no entry must come back UNDECLARED, not defaulted to anything.');
        $this->assertSame('guarded', $rows[1]['disposition']);
        $this->assertFalse($rows[1]['ownership_gated'],
            'With an empty manifest a `guarded` handler must read as NOT gated -- that is the assertion that catches a rule which is not on the route.');

        // the plan check must name THIS module
        $this->assertTrue($rows[1]['plan_checked']);
        $other = Inventory::classify([[
            'method' => 'POST', 'uri' => 'fake/thing', 'action' => 'Workdo\\Marketing\\app\\Http\\Controllers\\StoreController@updateData',
            'module' => 'Marketing', 'name' => null, 'authenticated' => true,
            'middleware' => ['App\\Http\\Middleware\\PlanModuleCheck:Helpdesk'],
        ]], [], []);
        $this->assertFalse($other[0]['plan_checked'], "A plan check naming ANOTHER module is not this module's plan check.");

        // and `auth` must not promote a route to gated
        $authOnly = Inventory::classify([[
            'method' => 'POST', 'uri' => 'fake/thing', 'action' => 'Workdo\\Marketing\\app\\Http\\Controllers\\StoreController@updateData',
            'module' => 'Marketing', 'name' => null, 'authenticated' => false, 'middleware' => [],
        ]], ['POST fake/thing' => 'auth'], []);
        $this->assertTrue($authOnly[0]['authenticated'], 'A manifest rule makes the route authenticated host-side.');
        $this->assertFalse($authOnly[0]['ownership_gated'], '`auth` must not count as an ownership gate.');
    }

    /**
     * THE DOCUMENT'S OWN TWO TABLES, ASSERTED AGAINST THE MEASUREMENT.
     *
     * `PHASE-05-MARKETING-MODULE-AUTHENTICATED-ROUTE-INVENTORY.md` restates the counts and the
     * disposition tally in prose tables, and in this project a duplicated figure is only safe if
     * something checks it -- eleven docblocks carried a stale model-caching figure, and the row this
     * inventory closes quoted per-phase figures that were wrong by 22 requirements because nothing
     * compared them with their source.
     *
     * Parsed from the Markdown rather than restated here, so there is still exactly ONE place each
     * number is written down. The parse is pinned by a floor so that a reformatted table reads as a
     * broken parse rather than as a pass.
     */
    public function test_the_inventory_document_quotes_the_measured_counts(): void
    {
        /*
         * BOTH DOCUMENTS, because there are two copies of these counts and this assertion read one.
         * `PHASE-05-P05-09-AUTHENTICATED-ROUTE-INVENTORY.md` quotes the same per-module table as the
         * executed evidence for the P05-09 row, and until 2026-12-03 nothing checked it -- which is
         * the hazard this assertion exists for, one document further out. Each document is read with
         * the SAME row strings, so neither can drift from the measurement or from the other.
         */
        $base = dirname(__DIR__, 3) . '/docs/development/phase-5/';

        // The delivered inventory: it carries the per-module table, the disposition tally and the
        // UNACCOUNTED FOR row.
        $path = $base . 'PHASE-05-MARKETING-MODULE-AUTHENTICATED-ROUTE-INVENTORY.md';

        $this->assertFileExists($path, 'The inventory document is gone; these counts have no reader.');

        $doc = (string) file_get_contents($path);

        // EVERY DOCUMENT THAT QUOTES THE PER-MODULE TABLE, READ SEPARATELY. The P05-09 evidence
        // document quotes the same five columns as its executed figures, and nothing checked that
        // copy until 2026-12-03. Each is asserted on its own content and NOT on the concatenation of
        // the two: a concatenated haystack passes when the row is in EITHER document, which is weaker
        // than reading one of them and would have left this second copy free to drift -- the very
        // thing a second copy of a figure is dangerous for.
        $quoting = [$path => $doc];

        foreach (['PHASE-05-P05-09-AUTHENTICATED-ROUTE-INVENTORY.md'] as $also) {
            $this->assertFileExists($base . $also, "A document quoting these counts is gone: {$also}");
            $quoting[$base . $also] = (string) file_get_contents($base . $also);
        }

        $rows = $this->rows();

        // ---- table 1: per-module counts -----------------------------------------------------
        $measured = [];

        foreach ($rows as $row) {
            $m = &$measured[$row['module']];
            $m['routed'] = ($m['routed'] ?? 0) + 1;
            $m['route_auth'] = ($m['route_auth'] ?? 0) + ($row['route_authenticated'] ? 1 : 0);
            $m['auth'] = ($m['auth'] ?? 0) + ($row['authenticated'] ? 1 : 0);
            $m['gated'] = ($m['gated'] ?? 0) + ($row['ownership_gated'] ? 1 : 0);
            $m['plan'] = ($m['plan'] ?? 0) + ($row['plan_checked'] ? 1 : 0);
            unset($m);
        }

        $seen = 0;

        foreach ($measured as $module => $m) {
            $line = '| ' . $module . ' | ' . implode(' | ', [$m['routed'], $m['route_auth'], $m['auth'], $m['gated'], $m['plan']]) . ' |';

            foreach ($quoting as $where => $content) {
                $this->assertStringContainsString($line, $content,
                    basename($where) . "'s per-module row for {$module} is not the measurement. Expected:\n  {$line}");
            }

            $seen++;
        }

        $this->assertSame(count(Inventory::MODULES), $seen, 'A module is missing from the measurement.');

        $totals = [
            array_sum(array_column($measured, 'routed')),
            array_sum(array_column($measured, 'route_auth')),
            array_sum(array_column($measured, 'auth')),
            array_sum(array_column($measured, 'gated')),
            array_sum(array_column($measured, 'plan')),
        ];

        foreach ($quoting as $where => $content) {
            $this->assertStringContainsString('| **total** | **' . implode('** | **', $totals) . '** |', $content,
                basename($where) . "'s total row is not the measurement. Expected: | **total** | **"
                . implode('** | **', $totals) . '** |');
        }

        // ---- table 2: the disposition tally --------------------------------------------------
        $tally = [];

        foreach ($rows as $row) {
            $tally[(string) $row['disposition']][$row['module']] = ($tally[(string) $row['disposition']][$row['module']] ?? 0) + 1;
        }

        $this->assertGreaterThanOrEqual(6, count($tally), 'Suspiciously few dispositions are in use; the join may have stopped matching.');

        foreach ($tally as $disposition => $perModule) {
            $cells = [];

            foreach (Inventory::MODULES as $module) {
                $cells[] = (string) ($perModule[$module] ?? 0);
            }

            $cells[] = '**' . array_sum($perModule) . '**';
            $tail = '| ' . implode(' | ', $cells) . ' |';

            $this->assertStringContainsString($tail, $doc,
                "The document's disposition tally has no row ending `{$tail}` for `{$disposition}`. "
                . 'Re-run tests/Support/Security/bin/inventory-marketing-module-routes.php and update section 3.');
        }

        // The "UNACCOUNTED FOR" row must still read all zeros, and the document must say so.
        $this->assertStringContainsString('| **UNACCOUNTED FOR** | 0 | 0 | 0 | **0** |', $doc,
            'The document no longer states that nothing is unaccounted for.');
    }
}
