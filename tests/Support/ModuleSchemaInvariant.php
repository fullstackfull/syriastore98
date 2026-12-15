<?php

namespace Tests\Support;

use Illuminate\Support\Facades\Schema;

/**
 * RESTORES, FOR THIS PROCESS, THE ONE PRODUCTION INVARIANT A TEST PROCESS BREAKS:
 * A MODULE MODEL CLASS THAT RESOLVES HAS ITS MODULE'S TABLES.
 *
 * =================================================================================================
 *  THE DEFECT THIS EXISTS FOR -- `GAP-840`, AND THE MECHANISM THE REGISTER RECORDED IS NOT THIS ONE
 * =================================================================================================
 *
 * `GAP-840` records that `tests/Feature/Commerce/ShippingQuoteForeignProductTest` answers HTTP 500
 * when some other class has run first, so a CROSS-TENANT shipping predicate goes unmeasured in the
 * full Feature suite while the file still reads as covering it. Reproduced on 2026-12-02:
 *
 *     php artisan test tests/Feature/Security/DigitalProductOwnershipTest.php \
 *                      tests/Feature/Commerce/ShippingQuoteForeignProductTest.php
 *       ->  2 failed   "the quote endpoint raised a 500, so nothing below measures the predicate"
 *     ShippingQuoteForeignProductTest alone  ->  8 passed
 *
 * THE REGISTER ATTRIBUTES IT TO MODULE ACTIVATION SURVIVING THE CLASS THAT MADE IT -- an
 * `add_on_managers` row plus `Module::find()`'s `Cache::rememberForever` under a per-process array
 * store -- and names two candidate fixes, both of which clear caches. MEASURED, THAT IS THE WRONG
 * MECHANISM AND NEITHER FIX WOULD HAVE WORKED. The 500's stack is:
 *
 *     app/Models/Cart.php:697   Cart::cart_list_cookie()
 *     app/Http/Controllers/CartController.php:784   CartController::get_shipping_method()
 *     SQLSTATE[HY000]: no such table: digital_product_images
 *
 * and the branch that gets there reads:
 *
 *     if (class_exists('\Workdo\DigitalProduct\app\Models\DigitalProductImage')) { ... }
 *
 * `class_exists()`. Not `ActivatedModule()`, not `module_is_active()`, not `AddOnManager`, and so
 * not anything a cache flush or a rolled-back row can influence. What survives is the
 * PROCESS-GLOBAL COMPOSER CLASSLOADER: `PackageServiceProvider::loadAddons()` calls
 * `$loader->addPsr4()` on the singleton, which outlives every application teardown --
 * `tests/Feature/Tenancy/ResidualTenancyExposureTest` already documents that scope, and
 * `Tests\Support\ComposerClassLoaderGuard` documents its negative-cache twin.
 *
 * MEASURED 2026-12-02 in a fresh process, which also rules out the obvious narrow remedy:
 *     before loadAddons(['DigitalProduct'])   class_exists = false   declared = false
 *     after  loadAddons(['DigitalProduct'])   class_exists = TRUE    declared = TRUE
 *
 * The class is not merely resolvable, it is DECLARED. So removing the psr-4 prefix again in the
 * activating class's `tearDown()` -- the narrow fix a reader reaches for first -- CANNOT work:
 * `class_exists()` answers true for a declared class without consulting any autoloader. The
 * pollution is irreversible inside the process, which is why this helper makes the OTHER side
 * consistent instead of trying to undo it.
 *
 * (The first attempt to measure the flip got `false` for both readings, because asking
 * `class_exists()` BEFORE `addPsr4()` records a permanent miss in the loader's `$missingClasses`
 * map and `findFile()` short-circuits on it for ever. That is the hazard `ComposerClassLoaderGuard`
 * was written for, arriving inside the probe written to measure its opposite -- noted because it is
 * the reason the two readings above are from a process that asks only once.)
 *
 * =================================================================================================
 *  WHY RESTORING THE SCHEMA IS A CORRECTION AND NOT A WORKAROUND
 * =================================================================================================
 *
 * In PRODUCTION the two always agree. `loadAddons()` registers a module's psr-4 prefix AND its
 * migration directory (`registerAddonMigrations()`), so a module whose classes resolve is a module
 * whose migrations are registered and have been run. A test process is the only place the two come
 * apart, and only because the activating class creates the module's tables INSIDE its own
 * `RefreshDatabase` transaction: SQLite rolls that DDL back at the end of that test, while the
 * autoloader keeps its registration for the rest of the run. The result is a state no installed
 * environment is ever in -- class present, table absent -- and it is that state, not the product,
 * that makes the quote 500.
 *
 * So this helper does not suppress a failure or relax an assertion. It puts the process back into
 * the only configuration production has, and the test then drives the real handler through the real
 * digital-classification branch and measures the real cross-tenant predicate. What it removes is a
 * foreign class's ability to decide whether a tenancy check runs at all.
 *
 * IT IS NOT A SUBSTITUTE FOR THE PRODUCT QUESTION, which is reported rather than changed here: a
 * module with an `add_on_managers` row whose migrations have not yet been run is a real (if
 * transient) production state -- the install window -- and in it a guest basket holding a digital
 * line raises a 500 out of a money path. Changing that branch's condition is a change to cart
 * pricing behaviour and belongs to whoever owns `Cart::cart_list_cookie()`.
 *
 * =================================================================================================
 *  WHAT IT DOES, AND WHAT IT DELIBERATELY DOES NOT
 * =================================================================================================
 *
 * For a named module it runs the migrations in `packages/workdo/<Module>/src/database/migrations`
 * that declare a table which is currently absent, and nothing else. The table a migration declares
 * is read from Laravel's own `create_<table>_table` filename convention; a migration whose name
 * does not match that convention is NOT run, and is returned in `skipped` rather than ignored in
 * silence, because a helper that quietly half-applies a schema is the same hazard one step along.
 *
 * It takes a module NAME rather than scanning every registered prefix on purpose. Running every
 * polluting module's migrations would make the schema depend on run order in a new way, which is
 * the property this is trying to remove.
 */
final class ModuleSchemaInvariant
{
    /**
     * Make `$module`'s tables present if its model classes resolve in this process.
     *
     * @return array{resolves: bool, created: list<string>, present: list<string>, skipped: list<string>}
     */
    public static function ensure(string $module, string $probeClass): array
    {
        $result = ['resolves' => false, 'created' => [], 'present' => [], 'skipped' => []];

        /*
         * THE QUESTION IS ASKED EXACTLY AS THE PRODUCT ASKS IT. `Cart::cart_list_cookie()` branches
         * on `class_exists()`, so that is the predicate: if it is false the handler takes the
         * else-branch, needs no table, and there is nothing to restore.
         */
        if (! class_exists($probeClass)) {
            return $result;
        }

        $result['resolves'] = true;

        $dir = base_path('packages/workdo/' . $module . '/src/database/migrations');

        foreach (glob($dir . '/*.php') ?: [] as $file) {
            $name = basename($file, '.php');

            if (preg_match('/_create_(.+)_table$/', $name, $m) !== 1) {
                $result['skipped'][] = $name;

                continue;
            }

            $table = $m[1];

            if (Schema::hasTable($table)) {
                $result['present'][] = $table;

                continue;
            }

            (require $file)->up();

            $result['created'][] = $table;
        }

        return $result;
    }
}
