<?php

namespace Tests\Unit\Modules;

use PHPUnit\Framework\TestCase;

/**
 * P05-20 — THE VENDORED CAMPAIGN-MODULE INVENTORY, PINNED TO THE TREE IT WAS MEASURED OVER.
 * =================================================================================================
 *
 * The owner's constraint: *"Do not create a second analytics or campaign engine if equivalent
 * functionality already exists"*, with the plan adding *"campaigns — inventory before building"*.
 * `P05-20`'s whole gap was that the inventory had never been performed, so the constraint had never
 * been tested against a real build decision.
 *
 * `docs/development/phase-5/PHASE-05-VENDORED-MODULE-INVENTORY.md` is that inventory. This file is
 * why its figures can be trusted a month from now: **a figure in a document that nothing checks is
 * how this project's per-phase table went stale by 22 requirements, and how eleven docblocks
 * carried a wrong model-caching figure.** A vendored update that changes any of it fails here, and
 * the reuse-or-wrap verdict gets re-read instead of inherited.
 *
 * **IT PINS THE THREE FACTS THE VERDICTS REST ON, not just the counts.** The counts say how big
 * each module is; the verdicts rest on what each one IS:
 *
 *   - `Campaigns` is a PAID PLACEMENT — its model carries `total_cost`, `payment_method` and
 *     `approval`, and its "analytics" view is fed only the campaign's own duration and cost, with
 *     no impression, click or order anywhere in it. A receipt drawn as a chart is not a rival
 *     analytics engine.
 *   - `marketing_contacts` is an INBOUND ENQUIRY INBOX (`message`, a `pending` status, a `note`) and
 *     not an audience list, so it does not overlap the first-party consent and send machinery.
 *   - `BoostSales` creates NO table and its resource handlers are empty, so there is nothing to
 *     reuse in either direction.
 *
 * **AND THAT NONE OF THE FOUR ENABLES ITSELF**, which bears directly on "reuse": a module no
 * install enables reaches no merchant, whatever it contains.
 *
 * THE LAYOUT IS `src/app/...`, NOT `src/Models` — measured, and the first pass of this count was
 * briefly wrong because a glob keyed on `src/Models/*.php` returns **zero for all four**. The
 * premise case below fails loudly rather than reporting zeroes if that ever changes.
 *
 * A UNIT TEST with no framework boot: it reads files.
 */
final class VendoredCampaignModuleInventoryTest extends TestCase
{
    /**
     * The §1 table of the inventory document, as measured on 2026-12-01.
     *
     * @var array<string, array<string, int>>
     */
    private const INVENTORY = [
        'Campaigns' => [
            'php' => 51, 'models' => 2, 'controllers' => 3, 'listeners' => 2, 'services' => 1,
            'datatables' => 1, 'migrations' => 2, 'tables' => 2, 'views' => 29, 'web_routes' => 22,
            'api_routes' => 0,
        ],
        'Marketing' => [
            'php' => 82, 'models' => 16, 'controllers' => 3, 'listeners' => 1, 'services' => 0,
            'datatables' => 2, 'migrations' => 16, 'tables' => 15, 'views' => 35, 'web_routes' => 30,
            'api_routes' => 1,
        ],
        'BoostSales' => [
            'php' => 14, 'models' => 0, 'controllers' => 1, 'listeners' => 0, 'services' => 0,
            'datatables' => 0, 'migrations' => 0, 'tables' => 0, 'views' => 5, 'web_routes' => 4,
            'api_routes' => 1,
        ],
        'RewardClubPoint' => [
            'php' => 24, 'models' => 1, 'controllers' => 1, 'listeners' => 1, 'services' => 0,
            'datatables' => 0, 'migrations' => 2, 'tables' => 1, 'views' => 11, 'web_routes' => 4,
            'api_routes' => 0,
        ],
    ];

    private function path(string $module, string $suffix = ''): string
    {
        return dirname(__DIR__, 3) . '/packages/workdo/' . $module . $suffix;
    }

    /** @return list<string> */
    private function glob(string $module, string $pattern): array
    {
        return glob($this->path($module, $pattern)) ?: [];
    }

    private function countFiles(string $module, string $extension): int
    {
        $found = 0;
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->path($module), \FilesystemIterator::SKIP_DOTS)
        );

        foreach ($iterator as $file) {
            if ($file->isFile() && str_ends_with($file->getFilename(), $extension)) {
                $found++;
            }
        }

        return $found;
    }

    /** @return list<string> the tables a module's migrations create */
    private function tables(string $module): array
    {
        $tables = [];

        foreach ($this->glob($module, '/src/database/migrations/*.php') as $migration) {
            if (preg_match_all("/Schema::create\(\s*'([^']+)'/", (string) file_get_contents($migration), $m)) {
                foreach ($m[1] as $table) {
                    $tables[] = $table;
                }
            }
        }

        return array_values(array_unique($tables));
    }

    private function routeCount(string $module, string $file): int
    {
        $path = $this->path($module, '/src/routes/' . $file);

        if (! is_file($path)) {
            return 0;
        }

        return preg_match_all(
            '/Route::(get|post|put|patch|delete|any|resource|match)\s*\(/',
            (string) file_get_contents($path)
        );
    }

    public function test_the_premise_that_all_four_modules_are_present_in_the_layout_measured(): void
    {
        foreach (array_keys(self::INVENTORY) as $module) {
            $this->assertDirectoryExists($this->path($module),
                "{$module} is not in the vendored tree, so every figure for it measures nothing");

            $this->assertDirectoryExists($this->path($module, '/src/app'),
                "{$module}'s code is not under `src/app`. The layout this inventory was measured "
                . 'over is `src/app/...`; a glob keyed on `src/Models` returns ZERO for all four, '
                . 'which is how the first pass of this count was briefly wrong. Re-measure rather '
                . 'than reporting zeroes.');
        }
    }

    public function test_each_module_is_the_size_the_inventory_states(): void
    {
        $measured = [];

        foreach (array_keys(self::INVENTORY) as $module) {
            $measured[$module] = [
                'php' => $this->countFiles($module, '.php'),
                'models' => count($this->glob($module, '/src/app/Models/*.php')),
                'controllers' => count($this->glob($module, '/src/app/Http/Controllers/*.php')),
                'listeners' => count($this->glob($module, '/src/app/Listeners/*.php')),
                'services' => count($this->glob($module, '/src/app/Services/*.php')),
                'datatables' => count($this->glob($module, '/src/DataTables/*.php')),
                'migrations' => count($this->glob($module, '/src/database/migrations/*.php')),
                'tables' => count($this->tables($module)),
                'views' => $this->countFiles($module, '.blade.php'),
                'web_routes' => $this->routeCount($module, 'web.php'),
                'api_routes' => $this->routeCount($module, 'api.php'),
            ];
        }

        $this->assertSame(self::INVENTORY, $measured,
            'A vendored campaign module has changed shape. `P05-20`\'s reuse-or-wrap verdict rests '
            . 'on what these modules ARE, so re-read '
            . 'docs/development/phase-5/PHASE-05-VENDORED-MODULE-INVENTORY.md against the new tree '
            . 'rather than adjusting these numbers to match it.');
    }

    /**
     * NONE OF THE FOUR ENABLES ITSELF, which is the fact that decides whether any of this is
     * reachable at all: `add_on_managers` is the row that loads a module and reaches a merchant,
     * and no seeder in any of the four writes one.
     */
    public function test_none_of_the_four_enables_itself(): void
    {
        $selfEnabling = [];

        foreach (array_keys(self::INVENTORY) as $module) {
            foreach ($this->glob($module, '/src/database/seeders/*.php') as $seeder) {
                $source = (string) file_get_contents($seeder);

                if (str_contains($source, 'add_on_managers') || str_contains($source, 'AddOnManager')) {
                    $selfEnabling[] = $module . '/' . basename($seeder);
                }
            }
        }

        $this->assertSame([], $selfEnabling,
            'A vendored campaign module now writes its own `add_on_managers` row, so it would '
            . 'load and reach merchants without an operator enabling it. That changes the '
            . 'inventory\'s reachability finding and it changes what "reuse" means.');
    }

    /**
     * CAMPAIGNS IS A PAID PLACEMENT, and its "analytics" measures no outcome.
     *
     * This is the single most load-bearing fact in the inventory: it is why the module is not the
     * campaign engine Phase 05 would otherwise build, and why its analytics view is not a rival
     * analytics engine either.
     */
    public function test_campaigns_is_a_paid_placement_whose_analytics_measures_no_outcome(): void
    {
        $model = (string) file_get_contents($this->path('Campaigns', '/src/app/Models/Campaigns.php'));

        foreach (['total_cost', 'total_days', 'payment_method', 'approval'] as $column) {
            $this->assertStringContainsString("'" . $column . "'", $model,
                "`Campaigns` no longer carries `{$column}`. The paid-placement reading of this "
                . 'module rests on those columns.');
        }

        $controller = (string) file_get_contents(
            $this->path('Campaigns', '/src/app/Http/Controllers/CampaignsController.php')
        );

        $this->assertStringContainsString('productAnalytics', $controller,
            'premise: the analytics handler still exists');

        /* The chart's data, sliced to the handler so this is not a search over the whole file. */
        $start = strpos($controller, 'function productAnalytics');
        $this->assertNotFalse($start);
        $body = substr($controller, $start, 900);

        foreach (['total_days', 'total_cost'] as $fed) {
            $this->assertStringContainsString($fed, $body,
                "the analytics handler no longer charts `{$fed}`");
        }

        foreach (['impression', 'click', 'order', 'view_count'] as $outcome) {
            $this->assertStringNotContainsString($outcome, $body, sprintf(
                /*
                 * `CampaignsController`, NOT `Campaigns`, AND THE CORRECTION WAS FORCED BY A
                 * CENSUS RATHER THAN BY TASTE. The method is on the vendored module's
                 * CONTROLLER (`packages/workdo/Campaigns/src/app/Http/Controllers/CampaignsController.php`),
                 * never on its model, so the old spelling named a method its own class does not
                 * have. It passed only because no first-party class was called `Campaigns`:
                 * `P05-09` added `App\Support\Marketing\Campaigns`, the bare short name then
                 * resolved to THAT, and `CitedMethodsExistTest` reported the citation as naming
                 * nothing. The gate was right twice over -- the citation was wrong before the
                 * collision, and a reader grepping `Campaigns` for it now lands in the wrong file.
                 */
                '`CampaignsController::productAnalytics()` now reads `%s`. It used to chart only the '
                . "campaign's own duration and cost -- a receipt drawn as a chart -- which is "
                . 'exactly why the inventory says it is not a rival analytics engine. If it now '
                . 'measures an outcome, that verdict needs re-reading.',
                $outcome
            ));
        }
    }

    /**
     * `marketing_contacts` IS AN INBOUND ENQUIRY INBOX, not an audience list — the fact behind
     * "no overlap with the first-party consent and send machinery".
     */
    public function test_the_marketing_contact_table_is_an_enquiry_inbox_and_not_an_audience(): void
    {
        $migrations = $this->glob('Marketing', '/src/database/migrations/*marketing_contacts*.php');

        $this->assertCount(1, $migrations,
            'premise: exactly one migration creates `marketing_contacts`');

        $source = (string) file_get_contents($migrations[0]);

        foreach (['message', 'status', 'note'] as $column) {
            $this->assertStringContainsString("'" . $column . "'", $source,
                "`marketing_contacts` no longer carries `{$column}`, which is what makes it an "
                . 'enquiry inbox rather than an audience list.');
        }

        foreach (['consent', 'unsubscribe', 'segment', 'opt_in', 'opt_out'] as $outbound) {
            $this->assertStringNotContainsString($outbound, $source, sprintf(
                '`marketing_contacts` now carries `%s`, i.e. it has grown outbound-contact '
                . 'semantics. The inventory says it does not overlap `MarketingContactState`, '
                . '`MarketingConsentEvent` and `MarketingUnsubscribeToken`; that is now in doubt.',
                $outbound
            ));
        }
    }

    /**
     * BOOSTSALES STORES NOTHING AND ITS RESOURCE HANDLERS ARE STILL EMPTY — the basis for
     * "nothing to reuse in either direction".
     */
    public function test_boostsales_still_stores_nothing_and_its_resource_handlers_are_empty(): void
    {
        $this->assertSame([], $this->tables('BoostSales'),
            '`BoostSales` now creates a table, so it stores data and the inventory\'s "nothing to '
            . 'reuse" verdict needs re-reading.');

        $controller = (string) file_get_contents(
            $this->path('BoostSales', '/src/app/Http/Controllers/BoostSalesController.php')
        );

        /*
         * The three WRITE handlers are the ones whose bodies are a bare `//`. Measured by slicing
         * each to the next `public function`, so this asks about the method rather than searching
         * the file -- the keyed-on-spelling failure CLAUDE.md records four times.
         */
        foreach (['store', 'update', 'destroy'] as $method) {
            $start = strpos($controller, 'function ' . $method . '(');

            $this->assertNotFalse($start, "`{$method}()` is gone from BoostSalesController");

            $rest = substr($controller, $start);
            $next = strpos($rest, 'public function', 10);
            $slice = $next === false ? $rest : substr($rest, 0, $next);

            /*
             * FROM THE BODY'S OPENING BRACE, not from `function`. The first form of this counted
             * from the signature and read ONE token for `store()` -- which was `$request` in
             * `store(Request $request): RedirectResponse`, i.e. its own parameter, not a
             * statement. The method would have looked non-empty for having an argument.
             */
            $brace = strpos($slice, '{');

            $this->assertNotFalse($brace, "`{$method}()` has no body brace");

            $body = substr($slice, $brace + 1);

            $statements = preg_match_all('/\$\w+|return\s|::|->/', $body);

            $this->assertSame(0, $statements, sprintf(
                '`BoostSalesController::%s()` now has a body (%d statement-ish tokens). It was an '
                . 'empty stub, which is part of why the inventory says there is no engine here.',
                $method,
                $statements
            ));
        }
    }
}
