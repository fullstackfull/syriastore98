<?php

namespace Tests\Feature\Modules;

use App\Facades\ModuleFacade as Module;
use App\Http\Controllers\ModuleController;
use App\Models\AddOnManager;
use App\Support\Modules\ModuleCompatibility;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Security\SecurityTestCase;

/**
 * MARKET-002 — THE COMPATIBILITY CHECK DRIVEN THROUGH THE REAL ENABLE HANDLER.
 *
 * `ModuleCompatibilityTest` proves the walk. This proves the walk is WIRED: that
 * `ModuleController::enable()` really consults it, really refuses, and really leaves the module
 * switched off — with packages on disk, `add_on_managers` rows, and a platform operator signed in.
 *
 * THE HANDLER IS CALLED DIRECTLY, NOT OVER HTTP, and CLAUDE.md §1 is why: a handler-level check
 * behind an `abort()`ing middleware is invisible to an HTTP test, because the middleware answers
 * first and the handler is never reached. `enable()` sits in the
 * `['auth','xss','setlocate','verified']` group, where `XSS::handle()`'s updater gate alone can
 * divert a `super admin` under `RefreshDatabase`. The refusal is keyed on the REASON — the message
 * names the module at fault, which only the compatibility check emits — and not on a status code,
 * because `redirect()->back()` is what BOTH a gate refusal and a missing row produce.
 *
 * THE OPERATOR IS SIGNED IN BECAUSE `module_is_active()` DEMANDS IT. CLAUDE.md: that helper
 * resolves its principal from `Auth::check()` FIRST, so with nobody signed in it answers false for
 * a module whose `add_on_managers` row says `is_enable = 1`, and every dependency would read as
 * inactive — a test that forgot this would pass for the wrong reason, in the refusing direction.
 * `ModuleLoadingPremiseTest` asserts that trap in both directions.
 *
 * THE PROBE PACKAGES ARE CREATED AND REMOVED BY THIS TEST, never committed. Nothing may be added
 * under `packages/workdo/` — it is the vendored tree (CLAUDE.md §2), and three separate censuses
 * assert it holds exactly 70 manifests. The tearDown removes only directories that were not there
 * in `setUp`, and does nothing at all if the baseline is empty, which is the same guard
 * `UploadedPackageIsRecordedAndNotLiveTest` uses and for the same reason: an empty baseline means
 * "I do not know what was here", and the blast radius would be all 70 vendored modules.
 */
class ModuleCompatibilityGateTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const CHILD = 'zz9ecompatchild';
    private const PARENT = 'zz9ecompatparent';
    private const GRANDPARENT = 'zz9ecompatgrand';

    private array $baseline = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->baseline = array_diff(scandir(base_path('packages/workdo')) ?: [], ['.', '..']);
        $this->assertNotEmpty($this->baseline, 'premise: the vendored tree must be readable.');
    }

    protected function tearDown(): void
    {
        if ($this->baseline !== []) {
            foreach (array_diff(scandir(base_path('packages/workdo')) ?: [], ['.', '..']) as $entry) {
                if (! in_array($entry, $this->baseline, true)) {
                    $this->rmrf(base_path('packages/workdo/' . $entry));
                }
            }
        }

        parent::tearDown();
    }

    private function rmrf(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            @unlink($path);

            return;
        }

        if (! is_dir($path)) {
            return;
        }

        foreach (array_diff(scandir($path) ?: [], ['.', '..']) as $entry) {
            $this->rmrf($path . '/' . $entry);
        }

        @rmdir($path);
    }

    /** A package on disk, with a manifest and nothing else — no code, so nothing can run. */
    private function package(string $name, array $manifest = []): void
    {
        $directory = base_path('packages/workdo/' . $name);

        if (! is_dir($directory)) {
            mkdir($directory, 0777, true);
        }

        file_put_contents($directory . '/module.json', json_encode(array_merge([
            'name' => $name,
            'alias' => $name,
            'version' => 1.0,
            'package_name' => $name,
        ], $manifest)));

        // `Module::find()` is `Cache::rememberForever($name)`, so a directory or row created after
        // something has already resolved this name is invisible without this.
        Module::moduleCacheForget($name);
    }

    /** Written through Eloquent on purpose: `AddOnManager` is `Cachable`, so a raw insert is unread. */
    private function row(string $name, int $enabled): AddOnManager
    {
        $row = AddOnManager::create([
            'module' => $name,
            'name' => $name,
            'monthly_price' => 0,
            'yearly_price' => 0,
            'is_enable' => $enabled,
            'is_display' => 1,
            'package_name' => $name,
        ]);

        Module::moduleCacheForget($name);

        return $row;
    }

    private function callEnable(string $name): void
    {
        $request = Request::create('/module-enable', 'POST', ['name' => $name]);
        $request->setLaravelSession(session()->driver());

        app(ModuleController::class)->enable($request);
    }

    private function enabledFlag(string $name): int
    {
        return (int) AddOnManager::where('module', $name)->first()?->is_enable;
    }

    #[Test]
    public function test_a_module_whose_declared_parent_is_switched_off_is_refused_and_stays_disabled(): void
    {
        $this->package(self::PARENT);
        $this->package(self::CHILD, ['parent_module' => [self::PARENT]]);
        $this->row(self::PARENT, 0);
        $this->row(self::CHILD, 0);

        $this->actingAs($this->makePlatformAdmin());
        $this->assertTrue(Module::has(self::CHILD), 'premise: the probe package is installed.');

        $this->callEnable(self::CHILD);

        $error = (string) session('error');

        $this->assertStringContainsString(self::PARENT, $error, 'The refusal must name the module at fault.');
        $this->assertStringContainsString('activate', $error);
        $this->assertSame(0, $this->enabledFlag(self::CHILD), 'The module must not have been enabled.');
    }

    #[Test]
    public function test_a_declared_parent_that_is_not_installed_says_so_instead_of_asking_for_activation(): void
    {
        $this->package(self::CHILD, ['parent_module' => ['zz9ecompatimaginary']]);
        $this->row(self::CHILD, 0);

        $this->actingAs($this->makePlatformAdmin());

        $this->callEnable(self::CHILD);

        $error = (string) session('error');

        $this->assertStringContainsString('zz9ecompatimaginary', $error);
        $this->assertStringContainsString('not installed', $error);
        $this->assertSame(0, $this->enabledFlag(self::CHILD));
    }

    /**
     * THE DEFECT. The old body recursed into an ACTIVE parent and threw the result away, so this
     * exact arrangement — child needs parent, parent is on, parent needs grandparent, grandparent
     * is off — ENABLED the child.
     */
    #[Test]
    public function test_an_unsatisfied_dependency_two_levels_down_refuses_the_enable(): void
    {
        $this->package(self::GRANDPARENT);
        $this->package(self::PARENT, ['parent_module' => [self::GRANDPARENT]]);
        $this->package(self::CHILD, ['parent_module' => [self::PARENT]]);
        $this->row(self::GRANDPARENT, 0);
        $this->row(self::PARENT, 1);
        $this->row(self::CHILD, 0);

        $this->actingAs($this->makePlatformAdmin());
        $this->assertTrue(module_is_active(self::PARENT), 'premise: the direct parent really is active.');

        $this->callEnable(self::CHILD);

        $error = (string) session('error');

        $this->assertStringContainsString(self::GRANDPARENT, $error, 'The refusal must name the transitive dependency.');
        $this->assertSame(0, $this->enabledFlag(self::CHILD));
    }

    /**
     * A MANIFEST DECLARING A STRING WAS A FATAL FROM THE ENABLE DOOR, and `parent_module` is the
     * uploader's text. The old body ran `foreach ($json['parent_module'] as ...)` over it.
     */
    #[Test]
    public function test_a_manifest_declaring_a_string_dependency_does_not_throw(): void
    {
        $this->package(self::CHILD, ['parent_module' => self::PARENT]);
        $this->row(self::CHILD, 0);

        $this->actingAs($this->makePlatformAdmin());

        $verdict = ModuleCompatibility::check(self::CHILD);

        $this->assertTrue($verdict['status'], 'A non-list declaration is read as no declaration, not as a fatal.');

        $this->callEnable(self::CHILD);

        $this->assertNull(session('error'), 'The enable must not have been refused by the compatibility check.');
    }

    /**
     * THE SATISFIED DIRECTION, through the real adapter rather than the handler.
     *
     * Deliberate: past the compatibility check `enable()` runs `Artisan::call('migrate ...')` and
     * `ModuleSeedGuard::seed()`, and a probe package with no migrations and no seeders makes the
     * outcome of THOSE the thing under test. The check's own verdict is what this file is about,
     * and the refusing direction above is what goes through the handler.
     */
    #[Test]
    public function test_the_adapter_is_satisfied_when_the_declared_parent_is_really_active(): void
    {
        $this->package(self::PARENT);
        $this->package(self::CHILD, ['parent_module' => [self::PARENT]]);
        $this->row(self::PARENT, 1);
        $this->row(self::CHILD, 0);

        $this->actingAs($this->makePlatformAdmin());

        $this->assertTrue(ModuleCompatibility::check(self::CHILD)['status']);

        Module::moduleCacheForget(self::PARENT);
        AddOnManager::where('module', self::PARENT)->first()->update(['is_enable' => 0]);
        Module::moduleCacheForget(self::PARENT);

        $this->assertFalse(
            ModuleCompatibility::check(self::CHILD)['status'],
            'Switching the parent off must flip the verdict, or the adapter is not reading the row at all.'
        );
    }

    /** The three states, resolved against the real platform for the reviewer's screen. */
    #[Test]
    public function test_it_resolves_the_three_states_against_the_real_platform(): void
    {
        $this->package(self::PARENT);
        $this->package(self::CHILD);
        $this->row(self::PARENT, 1);
        $this->row(self::CHILD, 0);

        $this->actingAs($this->makePlatformAdmin());

        $this->assertSame(
            [
                self::PARENT => ModuleCompatibility::STATE_ACTIVE,
                self::CHILD => ModuleCompatibility::STATE_INACTIVE,
                'zz9ecompatimaginary' => ModuleCompatibility::STATE_NOT_INSTALLED,
            ],
            ModuleCompatibility::statesOf([self::PARENT, self::CHILD, 'zz9ecompatimaginary'])
        );
    }

    /**
     * A NAME CARRYING A TRAVERSAL RESOLVES TO NOTHING, rather than to a manifest elsewhere in the
     * tree. `parent_module` is attacker-chosen text that reaches this resolver.
     */
    #[Test]
    public function test_a_dependency_name_that_escapes_the_package_root_is_not_installed(): void
    {
        $this->actingAs($this->makePlatformAdmin());

        $this->assertTrue(Module::has('Api'), 'premise: there IS a real module called Api to be reached.');

        foreach (['../../config', 'Api/src', '.', '..', 'Api/../Api'] as $hostile) {
            $this->assertSame(
                [$hostile => ModuleCompatibility::STATE_NOT_INSTALLED],
                ModuleCompatibility::statesOf([$hostile]),
                $hostile . ' resolved to something.'
            );
        }

        /*
         * THE NUL CASE IS THE ONE THAT WAS REALLY BROKEN, and it is asserted on its own because the
         * first implementation PASSED the four above and failed this one: `statesOf()` used PHP's
         * default `trim()`, whose charlist includes "\0", so `"Api\0"` became `"Api"` and the real
         * installed module's state was reported for a dependency nothing declares. Same shape as
         * the removal door's `"Api\0"` defect, recorded in `RemovableModule::verifiedName()`.
         */
        $this->assertSame(
            ["Api\0" => ModuleCompatibility::STATE_NOT_INSTALLED],
            ModuleCompatibility::statesOf(["Api\0"]),
            'A NUL-bearing name was sanitised into a real module instead of being refused.'
        );

        // A blank or non-string entry is dropped rather than keyed as ''.
        $this->assertSame([], ModuleCompatibility::statesOf(['', '   ', null, 42, []]));
    }
}
