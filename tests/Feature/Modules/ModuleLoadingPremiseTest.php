<?php

namespace Tests\Feature\Modules;

use App\Facades\ModuleFacade as Module;
use App\Models\AddOnManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Security\SecurityTestCase;

/**
 * THE PREMISE OF `ModuleCompatibilityGateTest` AND `ModuleCompatibilityTest`, ASSERTED.
 *
 * MARKET-002's compatibility check resolves a dependency's state through `Module::has()` and
 * `module_is_active()`. Four properties of that machinery decide whether a test of it measures
 * anything, each one recorded in CLAUDE.md as a real red run, and each one a way a green test could
 * mean nothing. They are asserted here, in both directions, so the compatibility tests cannot
 * silently start passing for the wrong reason:
 *
 *   1. `module_is_active()` resolves its principal from `Auth::check()` FIRST. With nobody signed
 *      in it answers FALSE for a module whose `add_on_managers` row says `is_enable = 1` — while
 *      the row, `Module::isEnabled()` and `Module::getByStatus(1)` all read true. A gate test that
 *      forgot to sign somebody in would therefore see every dependency as inactive and pass in the
 *      REFUSING direction for a reason that has nothing to do with the code under test.
 *   2. For a `super admin` it short-circuits to true for any installed, enabled module, which is
 *      why a platform operator is the right principal for the enable door.
 *   3. `Module::find()` is `Cache::rememberForever($name)`, so a directory or row created after
 *      something has already resolved that name changes nothing anything reads.
 *   4. `AddOnManager` is `Cachable`, so a raw `DB::table()` write leaves Eloquent reads serving the
 *      pre-write row for the rest of the test under `CACHE_STORE=array`.
 *
 * THIS FILE DOES NOT DEPEND ON THE `add_on_managers` REACHABILITY HALF of the module mechanism, and
 * says so because that is the half CLAUDE.md warns about hardest: `ActivatedModule()` intersects an
 * owner's activations with `Module::getByStatus(1)`, so with the table empty every module gate
 * answers `redirect()->route('dashboard')` — HTTP 200 on the dashboard, which a status-code
 * assertion photographs as the screen. Nothing here or in the compatibility tests asserts a status
 * code: the gate tests assert the LANDED outcome (the flashed refusal naming the module at fault,
 * and `is_enable` still 0) and this file asserts the helpers directly.
 */
class ModuleLoadingPremiseTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const PROBE = 'zz9epremisemod';

    private array $baseline = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->baseline = array_diff(scandir(base_path('packages/workdo')) ?: [], ['.', '..']);
        $this->assertNotEmpty($this->baseline, 'premise');
    }

    protected function tearDown(): void
    {
        if ($this->baseline !== []) {
            foreach (array_diff(scandir(base_path('packages/workdo')) ?: [], ['.', '..']) as $entry) {
                if (! in_array($entry, $this->baseline, true)) {
                    $directory = base_path('packages/workdo/' . $entry);

                    foreach (array_diff(scandir($directory) ?: [], ['.', '..']) as $file) {
                        @unlink($directory . '/' . $file);
                    }

                    @rmdir($directory);
                }
            }
        }

        parent::tearDown();
    }

    private function probe(int $enabled): void
    {
        $directory = base_path('packages/workdo/' . self::PROBE);

        if (! is_dir($directory)) {
            mkdir($directory, 0777, true);
        }

        file_put_contents($directory . '/module.json', json_encode([
            'name' => self::PROBE,
            'alias' => self::PROBE,
            'version' => 1.0,
            'package_name' => self::PROBE,
        ]));

        AddOnManager::create([
            'module' => self::PROBE,
            'name' => self::PROBE,
            'monthly_price' => 0,
            'yearly_price' => 0,
            'is_enable' => $enabled,
            'is_display' => 1,
            'package_name' => self::PROBE,
        ]);

        Module::moduleCacheForget(self::PROBE);
    }

    /**
     * TRAP 1 AND TRAP 2 TOGETHER, which is the only way either is convincing: the same row, the
     * same cache, the same module — and two different answers depending on who is signed in.
     */
    #[Test]
    public function test_module_is_active_answers_false_with_nobody_signed_in_and_true_for_the_operator(): void
    {
        $this->probe(1);

        $this->assertTrue(Module::has(self::PROBE), 'premise: the probe is installed.');
        $this->assertTrue(Module::isEnabled(self::PROBE), 'premise: the row says it is switched on.');
        $this->assertContains(self::PROBE, Module::getByStatus(1), 'premise: getByStatus agrees.');
        $this->assertSame(1, (int) AddOnManager::where('module', self::PROBE)->first()->is_enable, 'premise');

        $this->assertFalse(
            module_is_active(self::PROBE),
            'TRAP 1: with nobody signed in this helper answers false for an ENABLED module, because it '
            . 'resolves its principal from Auth::check() first. A compatibility test with no actor '
            . 'would see every dependency as inactive and pass in the refusing direction for free.'
        );

        $this->actingAs($this->makePlatformAdmin());

        $this->assertTrue(
            module_is_active(self::PROBE),
            'TRAP 2: for a super admin the helper short-circuits to true for any installed, enabled '
            . 'module. This is the principal the enable door really runs as.'
        );
    }

    /** The other direction of trap 2: a switched-off module is inactive even for the operator. */
    #[Test]
    public function test_the_operator_does_not_see_a_switched_off_module_as_active(): void
    {
        $this->probe(0);

        $this->actingAs($this->makePlatformAdmin());

        $this->assertTrue(Module::has(self::PROBE), 'premise: it IS installed.');
        $this->assertFalse(module_is_active(self::PROBE));
    }

    /** TRAP 3. `Module::find()` is `Cache::rememberForever`, keyed on the bare module name. */
    #[Test]
    public function test_a_row_created_after_find_has_resolved_the_name_is_invisible_until_the_cache_is_forgotten(): void
    {
        $this->actingAs($this->makePlatformAdmin());

        $directory = base_path('packages/workdo/' . self::PROBE);
        mkdir($directory, 0777, true);
        file_put_contents($directory . '/module.json', json_encode(['name' => self::PROBE, 'version' => 1.0]));

        Module::moduleCacheForget(self::PROBE);

        // Resolve the name while there is no row, which is what caches the miss.
        $this->assertFalse(Module::find(self::PROBE)->isEnabled());

        AddOnManager::create([
            'module' => self::PROBE,
            'name' => self::PROBE,
            'is_enable' => 1,
            'is_display' => 1,
            'package_name' => self::PROBE,
        ]);

        $this->assertFalse(
            Module::find(self::PROBE)->isEnabled(),
            'TRAP 3: the cached Module object still carries the addon it resolved BEFORE the row existed.'
        );

        Module::moduleCacheForget(self::PROBE);

        $this->assertTrue(
            Module::find(self::PROBE)->isEnabled(),
            'And it reads true once the name is forgotten, so the fixture helpers must forget it.'
        );
    }

    /** TRAP 4. `AddOnManager` is `Cachable`: a raw write leaves an Eloquent read stale. */
    #[Test]
    public function test_a_raw_write_to_add_on_managers_is_invisible_to_an_eloquent_read(): void
    {
        $this->probe(0);

        $this->assertSame(0, (int) AddOnManager::where('module', self::PROBE)->first()->is_enable, 'premise');

        DB::table('add_on_managers')->where('module', self::PROBE)->update(['is_enable' => 1]);

        $this->assertSame(
            1,
            (int) DB::table('add_on_managers')->where('module', self::PROBE)->value('is_enable'),
            'premise: the table really was written.'
        );

        $this->assertSame(
            0,
            (int) AddOnManager::where('module', self::PROBE)->first()->is_enable,
            'TRAP 4: the model is Cachable, so the Eloquent read still serves the pre-write row. Every '
            . 'fixture in the compatibility tests writes through Eloquent for exactly this reason.'
        );

        (new AddOnManager)->flushCache();

        $this->assertSame(
            1,
            (int) AddOnManager::where('module', self::PROBE)->first()->is_enable,
            'And flushing the model cache is what makes the raw write visible.'
        );
    }

    /**
     * THE HALF THE COMPATIBILITY CHECK ACTUALLY READS, pinned so a change to `Module::has()` cannot
     * quietly make the whole check inert: it is keyed on the package DIRECTORY, not on a row.
     */
    #[Test]
    public function test_has_is_keyed_on_the_package_directory_and_not_on_a_row(): void
    {
        Cache::forget(self::PROBE);

        $this->assertFalse(Module::has(self::PROBE), 'premise: nothing on disk, nothing installed.');

        AddOnManager::create([
            'module' => self::PROBE,
            'name' => self::PROBE,
            'is_enable' => 1,
            'is_display' => 1,
            'package_name' => self::PROBE,
        ]);
        Module::moduleCacheForget(self::PROBE);

        $this->assertFalse(
            Module::has(self::PROBE),
            'A row alone does not install a module: has() reads the directories under packages/workdo.'
        );

        $this->probe(1);

        $this->assertTrue(Module::has(self::PROBE), 'And the directory is what makes it installed.');
    }
}
