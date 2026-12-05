<?php

namespace Tests\Feature\Setup;

use App\Models\Store;
use Database\Seeders\PermissionTableSeeder;
use Database\Seeders\PlansTableSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * A CLEAN DATABASE MUST BE SEEDABLE ON THE DOCUMENTED DEV PATH.
 * =================================================================================================
 *
 * `migrate:fresh --seed` failed at `DatabaseSeeder` on SQLite, which `CLAUDE.md` names as the
 * documented dev and test database. So nobody could create a working database from scratch.
 *
 * ROOT CAUSE, and it is an asymmetry INSIDE ONE FILE rather than a missing default:
 * `PermissionTableSeeder` creates two stores. The SUPER ADMIN's (`Store::create` with keys
 * name/email/slug/created_by/default_language) omits `theme_id`; the MERCHANT's, fifty lines below,
 * passes `'theme_id' => 'stylique'`. `stores.theme_id` is `$table->string('theme_id')` --
 * NOT NULL, no default -- so the first insert supplies no value for a column that requires one.
 *
 * WHY IT WAS INVISIBLE ON MYSQL. MySQL's non-strict mode accepts the missing value and writes the
 * empty string. SQLite refuses it. So the defect is not "SQLite is fussy": the operator's store row
 * has carried an EMPTY `theme_id` on every MySQL environment ever seeded, and SQLite is simply the
 * first engine to say so.
 *
 * WHY SETTING IT CHANGES NO RENDERING. A Phase 03 M0 workstream already measured the empty-string
 * case and installed the same fallback in all three consumers -- `ActiveTheme::handle()`,
 * `ViewServiceProvider` and `getThemeSetting()` -- each resolving `config('theme.active')` when
 * `theme_id` is empty. So an operator store with `''` already renders the configured theme at
 * runtime. Seeding that same value states explicitly what the stack already falls back to, which is
 * the reason this is a seeder fix and NOT a migration: making the column nullable would be a
 * persistent schema change, and it would leave the three runtime fallbacks carrying a case the
 * seeder no longer produces.
 *
 * ONLY A FRESH DATABASE IS AFFECTED. Both inserts sit inside `if (empty($superadmin))` /
 * `if (empty($company))`, so an existing environment re-running the seeder writes no store at all.
 */
class CleanDatabaseSeedsTest extends TestCase
{
    use RefreshDatabase;

    /**
     * PREMISE: the column really does require a value. If someone later gives `theme_id` a default
     * or makes it nullable, the assertions below would pass while guarding nothing, so this must
     * fail loudly and say so rather than go quiet.
     */
    public function test_premise_the_theme_id_column_requires_a_value(): void
    {
        $column = collect(DB::select('PRAGMA table_info(stores)'))
            ->firstWhere('name', 'theme_id');

        $this->assertNotNull($column, 'PREMISE: stores.theme_id no longer exists.');

        $this->assertSame(1, (int) $column->notnull,
            'PREMISE FAILED: stores.theme_id is now nullable, so an omitted value no longer breaks '
            . 'the seed. Re-read the migration before trusting the cases below.');

        $this->assertNull($column->dflt_value,
            'PREMISE FAILED: stores.theme_id now has a database default, which would supply the '
            . 'value the seeder is asserted to supply.');
    }

    /**
     * THE DEFECT ITSELF, DRIVEN. The seeder is RUN, not read: a test that grepped the file for
     * `theme_id` would pass against a value assigned in the wrong one of the two inserts.
     */
    public function test_the_seeder_creates_both_stores_on_a_clean_database(): void
    {
        $this->seed(PlansTableSeeder::class);
        $this->seed(PermissionTableSeeder::class);

        $stores = Store::withoutGlobalScopes()->get();

        $this->assertCount(2, $stores,
            'The seeder must create the operator store AND the merchant store. One missing means an '
            . 'insert was refused -- which is the defect this file exists for.');
    }

    /**
     * AND NEITHER STORE CARRIES AN EMPTY THEME. This is the half that keeps the fix honest: the
     * insert could be made legal by writing `''` explicitly, which would satisfy the case above
     * while preserving the broken asset URLs the M0 work measured (`themes//assets/...`, six of
     * them, all 404).
     */
    public function test_neither_seeded_store_carries_an_empty_theme(): void
    {
        $this->seed(PlansTableSeeder::class);
        $this->seed(PermissionTableSeeder::class);

        foreach (Store::withoutGlobalScopes()->get() as $store) {
            $this->assertNotSame('', (string) $store->theme_id, sprintf(
                'Store "%s" was seeded with an EMPTY theme_id. Every asset URL the layout builds '
                . 'becomes `themes//assets/...` and 404s, and `Theme::set(\'\')` undoes the view '
                . 'root the middleware resolved.',
                $store->name
            ));
        }
    }
}
