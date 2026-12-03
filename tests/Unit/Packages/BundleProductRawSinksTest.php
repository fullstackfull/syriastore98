<?php

namespace Tests\Unit\Packages;

use PHPUnit\Framework\TestCase;

/**
 * MASTER PLAN `PRD-005` (`GAP-184`) — THE BUNDLEPRODUCT MODULE'S READ SURFACES, AS A LEDGER THE
 * UNIT SUITE ENFORCES.
 * ===============================================================================================
 *
 * The module is vendored and is not edited. What the host does about its two unscoped reads is a
 * view composer and a DataTable subclass, each of which is a REPLACEMENT for something upstream:
 *
 *   * `App\View\Composers\BundleProductStorefrontScope` — the last writer of the member list the
 *     module pushes into its storefront slider (`ViewComposer::boot()`'s two unscoped reads);
 *   * `App\DataTables\TenantScopedBundleProductData` — a full REBUILD of
 *     `BundleProductData::dataTable()`, bound over it in `AppServiceProvider`.
 *
 * A replacement goes stale silently. After a module update the host would keep narrowing a key the
 * module no longer pushes, or keep a rebuilt method that is missing a column upstream has added,
 * and nobody would know. `BundleProductStorefrontReadTest` and `BundleProductMerchantListReadTest`
 * pin the vendored EXPRESSIONS by string, but both are Feature tests and **the Feature suite does
 * not run when the Unit suite is red** (CLAUDE.md §3). So the part that needs no database is here:
 *
 *   1. the hash of each vendored file the host replaces a read of — a change upstream is the
 *      prompt to re-diff the host's copy against it, and for `dataTable()` that is not optional:
 *      the host REBUILDS the method, so a column added or reshaped upstream is simply not in the
 *      host's version;
 *   2. the number of `rawColumns(` calls in every class of the module and of `{!! !!}` prints in
 *      every view — a new one, or one that moved, is a read to classify;
 *   3. that the host's rebuild does not call `parent::dataTable()`, which is the measured trap:
 *      yajra keeps EVERY registered closure, so the vendored unscoped `\App\Models\Product::find()`
 *      cells would RUN -- querying for nothing, and turning a malformed stored member list into a
 *      500 for the whole screen. Corrected 2026-12-03: a scoped closure added after them is NOT
 *      dead code, because `DataProcessor::editColumns()` runs every closure and the later one wins
 *      the printed value. The crash path is the reason to rebuild, not value precedence. The
 *      tenancy skill's rule 2 records that exact mistake taking the operator's list down next door
 *      in Helpdesk.
 *
 * A failure here is not a bug in the host. It is the module changing under replacements that were
 * written against the old one: read the module's diff, update the host's copy, then update this
 * ledger. `HelpdeskRawSinksTest` is the pattern and the reasoning is the same.
 */
final class BundleProductRawSinksTest extends TestCase
{
    private const MODULE = __DIR__ . '/../../../packages/workdo/BundleProduct/src';

    /** sha256 of each vendored file the host replaces a read of, line endings normalised */
    private const PINNED = [
        // rebuilt by App\DataTables\TenantScopedBundleProductData (dataTable() only; query(), html(),
        // getColumns() and filename() are inherited)
        'DataTables/BundleProductData.php' => '45d9664c421397b7fd4f4aa50dcbe45d4f06f7d1886b0f49180f4cc278bdf7ac',
        // the two unscoped storefront reads, contained by App\View\Composers\BundleProductStorefrontScope
        'app/Providers/ViewComposer.php' => 'e34589d931f076ccb26eab0b07193c2b47847f8be1b3a3a82d98183c44b92e72',
        // the blade whose `bundle_products_data` key that composer is the last writer of
        'resources/views/pages/bundle_product_slider.blade.php' => '16d5e4811459e878242dae44e8b3e13ab679086a99d8c44e52585e9aa355ebf8',
        // the writer the two ownership guards wrap, and the `edit()` whose option lists are the
        // reason the edit modal is NOT part of this finding (see test_the_modules_raw_prints_...)
        'app/Http/Controllers/BundleProductController.php' => 'ccaa4a3ee714cf47836427f1f2e7cc3544cf982337b3a3cb540beab54f00c5df',
    ];

    /** per file: how many `rawColumns(` calls, and what the host does about them */
    private const RAW_COLUMNS = [
        // ['action','product_id','bundle_products']. Rebuilt by App\DataTables\TenantScopedBundleProductData:
        // each product lookup carries a `store_id` and each name goes through e(). Classified in
        // Tests\Unit\Security\DataTableRawColumnsTest::MANIFEST under the host file.
        'DataTables/BundleProductData.php' => 1,
    ];

    /**
     * per file: how many `{!! !!}` the module prints.
     *
     * READ IN THIS PASS, and every one of the thirteen is a `Form::` facade call — `Form::open`,
     * `Form::close`, `Form::label`, `Form::select` — not a print of stored text. NOT COVERED by
     * anything the host does, and recorded as not needing to be, for one reason that is about
     * tenancy rather than markup: both `Form::select` option lists come from
     * `Product::where('store_id', getCurrentStore())->pluck('name','id')` in
     * `BundleProductController::create()` and `::edit()`, so a historical row's FOREIGN member is
     * not an option at all and no foreign name is rendered. That is why the edit modal is not part
     * of `PRD-005`'s historical-read finding and the list screen is.
     */
    private const RAW_PRINTS = [
        'resources/views/action.blade.php' => 2,        // Form::open / Form::close around the delete button
        'resources/views/create.blade.php' => 5,        // Form::open/close, two labels, the member select
        'resources/views/edit.blade.php' => 5,          // the same, over Form::model
        'resources/views/enable_button.blade.php' => 1, // the marketplace toggle's form
    ];

    /** @return array<string, string> relative path => contents, for every file under $dir with this extension */
    private static function filesUnder(string $dir, string $extension): array
    {
        $base = realpath(self::MODULE);
        $found = [];

        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->isFile() && str_ends_with($file->getFilename(), $extension)) {
                $found[ltrim(substr($file->getRealPath(), strlen($base)), '/')] = (string) file_get_contents($file->getRealPath());
            }
        }

        ksort($found);

        return $found;
    }

    public function test_the_module_is_where_the_ledger_looks(): void
    {
        $this->assertDirectoryExists(self::MODULE,
            'Premise: the vendored BundleProduct module is absent, so every count below is vacuously zero.');
        $this->assertNotEmpty(self::filesUnder(self::MODULE . '/resources/views', '.blade.php'));
        $this->assertNotEmpty(self::filesUnder(self::MODULE . '/DataTables', '.php'));
    }

    public function test_the_modules_raw_columns_are_the_ones_the_host_knows_about(): void
    {
        $counts = [];

        foreach (self::filesUnder(self::MODULE, '.php') as $path => $source) {
            if (($n = substr_count($source, 'rawColumns(')) > 0) {
                $counts[$path] = $n;
            }
        }

        $expected = self::RAW_COLUMNS;
        ksort($expected);

        $this->assertSame($expected, $counts,
            'The BundleProduct module declares a different set of `rawColumns(` than the host was '
            . 'written against. A raw column prints whatever the closure returns straight into the '
            . 'merchant\'s page: read it, cover it with the bound subclass in AppServiceProvider, '
            . 'classify it in Tests\\Unit\\Security\\DataTableRawColumnsTest, and update '
            . 'BundleProductRawSinksTest::RAW_COLUMNS.');
    }

    public function test_the_modules_raw_prints_are_the_ones_the_host_knows_about(): void
    {
        $counts = [];

        foreach (self::filesUnder(self::MODULE, '.blade.php') as $path => $source) {
            if (($n = substr_count($source, '{!!')) > 0) {
                $counts[$path] = $n;
            }
        }

        $expected = self::RAW_PRINTS;
        ksort($expected);

        $this->assertSame($expected, $counts,
            'The BundleProduct module prints a different number of `{!! !!}` than the host was '
            . 'written against. Every one the host read was a `Form::` call over a store-scoped '
            . 'option list; a new one may not be. Read it and update '
            . 'BundleProductRawSinksTest::RAW_PRINTS.');
    }

    public function test_the_vendored_files_are_the_ones_the_host_replacements_were_read_against(): void
    {
        foreach (self::PINNED as $path => $hash) {
            $full = self::MODULE . '/' . $path;

            $this->assertFileExists($full, "{$path} is gone from the module. Re-read what the host still replaces.");

            $source = str_replace("\r\n", "\n", (string) file_get_contents($full));

            $this->assertSame($hash, hash('sha256', $source),
                "{$path} changed upstream. Re-diff the host's replacement against it — "
                . 'App\\DataTables\\TenantScopedBundleProductData REBUILDS `dataTable()`, so a '
                . 'column added or reshaped upstream is simply not in the host\'s version, and '
                . 'App\\View\\Composers\\BundleProductStorefrontScope is the last writer of a view '
                . 'key the module may have renamed. Then update the hash here.');
        }
    }

    /**
     * THE TRAP, PINNED WHERE IT IS CHEAP TO READ: the host's rebuild must not delegate.
     *
     * Asserted in both directions — the host does not call `parent::dataTable()`, AND the vendored
     * closures are still there to have been inherited, so this is not a pin on a method that has
     * gone away. The Feature file drives the behaviour; this is the tripwire that runs first.
     */
    public function test_the_host_rebuild_does_not_delegate_to_the_vendored_cells(): void
    {
        $host = self::code(dirname(__DIR__, 3) . '/app/DataTables/TenantScopedBundleProductData.php');

        $this->assertStringContainsString('function dataTable(', $host,
            'the host subclass no longer rebuilds `dataTable()` at all, so the vendored unscoped '
            . 'cells are what the merchant\'s list renders');

        $this->assertStringNotContainsString('parent::dataTable(', $host,
            'the host subclass delegates to the vendored `dataTable()`. Yajra keeps every closure '
            . 'that is registered, so the vendored `\\App\\Models\\Product::find()` cells would RUN: '
            . 'they query for nothing, and a malformed stored member list becomes a 500 for the '
            . 'whole screen. (The later closure DOES win the printed value -- so delegating is a '
            . 'crash and a waste, not a leak. Rebuild the method.)');

        $vendored = self::code(self::MODULE . '/DataTables/BundleProductData.php');

        $this->assertStringContainsString('$bundleProduct = \App\Models\Product::find($productId);', $vendored,
            'premise: the vendored MEMBER cell no longer resolves by a bare id, so there is nothing '
            . 'left to inherit and the pin above measures nothing. If upstream has scoped it, '
            . 're-read the host replacement before changing it.');

        $this->assertStringContainsString('$pro = \App\Models\Product::find($product->product_id);', $vendored,
            'premise: the vendored PARENT cell no longer resolves by a bare id either');
    }

    /**
     * THE VEHICLE, PINNED WHERE IT RUNS FIRST: the subclass is bound over the vendored class.
     *
     * Without the binding the controller is handed the VENDORED DataTable and every containment
     * below it is unreachable — a mutation that deletes this one line reopens the whole finding
     * and is invisible to everything else in the Unit suite. The Feature file proves the container
     * really hands the subclass over (`assertInstanceOf` on a resolved instance); this is the
     * tripwire, and it is a source read because the module's classes are not loadable here.
     *
     * BY NAME, and that is asserted too: nothing in the host loads either class, so a `::class` on
     * the module's own name is what makes the binding cost nothing while the module is off.
     */
    public function test_the_subclass_is_bound_over_the_vendored_class(): void
    {
        $provider = self::code(dirname(__DIR__, 3) . '/app/Providers/AppServiceProvider.php');

        $this->assertStringContainsString(
            'bind(\Workdo\BundleProduct\DataTables\BundleProductData::class, \App\DataTables\TenantScopedBundleProductData::class)',
            $provider,
            'nothing binds App\DataTables\TenantScopedBundleProductData over the module\'s own '
            . 'DataTable, so BundleProductController::index() is handed the VENDORED class and both '
            . 'of its unscoped `\App\Models\Product::find()` cells are live again.'
        );
    }

    /**
     * A TRIPWIRE ON THE PREDICATE ITSELF, AND IT IS STATED AS ONE.
     *
     * The measurement is `BundleProductMerchantListReadTest`, which drives the real route with two
     * tenants and reads the draw. This counts the `store_id` predicates in the rebuilt method's
     * two product lookups, so a mutation that removes one reddens in the suite CI blocks on rather
     * than only in the Feature suite, which does not run when Unit is red.
     *
     * TWO, exactly: one per lookup. A third would be a lookup nobody has read.
     */
    public function test_both_product_lookups_in_the_rebuild_carry_a_store_predicate(): void
    {
        $host = self::code(dirname(__DIR__, 3) . '/app/DataTables/TenantScopedBundleProductData.php');

        $this->assertSame(2, substr_count($host, "->where('store_id', \$storeId)"),
            'the rebuilt `dataTable()` no longer puts exactly two `store_id` predicates on its two '
            . 'product lookups (the row\'s PARENT and its MEMBERS). One missing is the cross-tenant '
            . 'read this class exists to close; a third is a lookup nobody has read.');

        $this->assertSame(1, substr_count($host, "->where('id', \$parentId)"),
            'premise: the PARENT lookup is no longer spelled the way the count above assumes');
        $this->assertSame(1, substr_count($host, "->whereIn('id', \$ids)"),
            'premise: the MEMBER lookup is no longer spelled the way the count above assumes');
    }

    /** the source with its comments removed, by the tokenizer and not by a regex */
    private static function code(string $path): string
    {
        $out = '';

        foreach (token_get_all((string) file_get_contents($path)) as $token) {
            if (is_array($token)) {
                if ($token[0] === T_COMMENT || $token[0] === T_DOC_COMMENT) {
                    continue;
                }
                $out .= $token[1];
            } else {
                $out .= $token;
            }
        }

        return $out;
    }
}
