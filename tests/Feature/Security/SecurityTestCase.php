<?php

namespace Tests\Feature\Security;

use App\Models\Order;
use App\Models\Role;
use App\Models\Store;
use App\Models\User;
use Tests\TestCase;

/**
 * Shared fixtures for the Phase 1B P0 security regression suites.
 *
 * Only UserFactory exists in this codebase, so tenants are built explicitly
 * here rather than through factories. Every helper is deliberately small and
 * returns a real persisted row, because the assertions these suites make are
 * about database state ("the discriminator is provably unchanged"), not just
 * about HTTP status codes.
 */
abstract class SecurityTestCase extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Laratrust caches a user's roles and permissions for
        // config('laratrust.cache.expiration_time') seconds
        // (UserDefaultChecker.php:159-163). These suites grant a permission and
        // then immediately assert on it in the same request lifecycle, so the
        // cache would serve the pre-grant answer and isAbleTo() would return
        // false for a user who genuinely holds the permission -- making an
        // authorization test pass for the wrong reason.
        //
        // This is a test-fixture concern, not a production defect: in
        // production, permissions are seeded long before they are checked.
        config(['laratrust.cache.enabled' => false]);

        $this->satisfyUpdaterGate();
    }

    /**
     * XSS::handle() (app/Http/Middleware/XSS.php:27-48) contains an UPDATER GATE that
     * fires for `type == 'super admin'` ONLY. It globs every migration filename on disk --
     * database/migrations plus, for each of the 69 modules, packages/workdo/<Module>/src/
     * Database/Migrations and .../src/database/migrations -- diffs that against the
     * `migrations` table, and on any difference returns
     * `redirect()->route('LaravelUpdater::welcome')` BEFORE $next($request).
     *
     * RefreshDatabase runs database/migrations only; the module migrations are never
     * recorded. So in every test, for a platform admin, the gate sees ~hundreds of pending
     * migrations and redirects to /update. The controller is never reached.
     *
     * That silently invalidates super-admin web-route tests in BOTH directions:
     *   - a test asserting the platform admin IS allowed fails, because nothing happened;
     *   - and far worse, a test asserting the platform admin is DENIED, or that some row
     *     was NOT modified, PASSES WITHOUT EXERCISING THE CONTROL AT ALL, because the
     *     request was redirected before it reached the code under test. A green assertion
     *     then proves nothing.
     *
     * This records every on-disk migration name as already run, which is the state of a
     * fully migrated production install -- the state these suites mean to test against.
     * It touches only the framework's `migrations` bookkeeping table; no application table,
     * no application code, and no production behaviour is changed. The globbing mirrors the
     * middleware's own so the two cannot drift apart silently.
     */
    protected function satisfyUpdaterGate(): void
    {
        if (!\Illuminate\Support\Facades\Schema::hasTable('migrations')) {
            return;
        }

        $onDisk = collect(\Illuminate\Support\Facades\File::glob(base_path('database/migrations/*.php')))
            ->map(fn ($path) => \Illuminate\Support\Facades\File::name($path));

        foreach (\App\Facades\ModuleFacade::allModules() as $module) {
            foreach ([
                base_path("packages/workdo/{$module->name}/src/Database/Migrations"),
                base_path("packages/workdo/{$module->name}/src/database/migrations"),
            ] as $dir) {
                if (\Illuminate\Support\Facades\File::exists($dir)) {
                    $onDisk = $onDisk->merge(
                        collect(\Illuminate\Support\Facades\File::glob("{$dir}/*.php"))
                            ->map(fn ($path) => \Illuminate\Support\Facades\File::name($path))
                    );
                }
            }
        }

        $recorded = \Illuminate\Support\Facades\DB::table('migrations')->pluck('migration');
        $missing = $onDisk->unique()->diff($recorded)->values();

        if ($missing->isEmpty()) {
            return;
        }

        $batch = (int) (\Illuminate\Support\Facades\DB::table('migrations')->max('batch') ?? 0) + 1;

        $missing->chunk(200)->each(function ($chunk) use ($batch) {
            \Illuminate\Support\Facades\DB::table('migrations')->insert(
                $chunk->map(fn ($name) => ['migration' => $name, 'batch' => $batch])->all()
            );
        });
    }

    /**
     * A platform operator. `type` is compared against this literal throughout
     * the application (StoreController:43, AddonController:21/:153,
     * EmailIsVerified:46, User::creatorId():97).
     */
    protected function makePlatformAdmin(array $attributes = []): User
    {
        return User::factory()->create(array_merge([
            'type' => 'super admin',
            'created_by' => null,
            'is_active' => 1,
            'email_verified_at' => now(),
        ], $attributes));
    }

    /**
     * THE OPERATOR AS A SEEDED DATABASE ACTUALLY HAS THEM. `GAP-460`.
     *
     * `makePlatformAdmin()` above builds a `users` row with `type => 'super admin'`, NO role and
     * therefore NO permission. **That state does not exist in production**, and believing it did
     * cost a real disposition: `StorePolicy::administerIdentity()` asks `isAbleTo('Edit User')`
     * before it asks about operator status, and against that fixture the platform operator is
     * refused -- which read as CLAUDE.md's operator-first defect and as a production lockout.
     *
     * IT IS NOT ONE, AND THE REASON IS MEASURED RATHER THAN ARGUED.
     * `database/seeders/PermissionTableSeeder.php` calls `Utility::addNewData()`, which grants the
     * role named `super admin` the 29 names in its own `$superadminNewPermission` array --
     * `Edit User` among them -- and the same call runs from
     * `AuthenticatedSessionController::store()` on EVERY successful login. On a throwaway MariaDB
     * 10.11, `migrate` plus the real seeder chain, the seeded operator answers
     * `isAbleTo('Edit User')` **TRUE** and `administerIdentity()` **TRUE**.
     * `tests/Support/Security/bin/verify-operator-edit-user-grant-on-mysql.php` is that run,
     * 21 checks, and it is a script rather than a test because the suite runs under
     * `RefreshDatabase` with the seeders OFF -- so "what does a seeded database answer" is not a
     * question any test here is able to put.
     *
     * SO THIS HELPER GRANTS NOTHING OF ITS OWN. The project's standing rule is that a fixture
     * granting a permission the seeder does not grant is an unrepresentative fixture, and the way
     * to be sure of that is not to copy the list -- it is to call the same code production calls.
     * This creates the role row, assigns it, and then runs `addNewData()`. Whatever production
     * gives the operator, this fixture gives the operator, and if that set ever changes the two
     * change together. `addNewData()` needs no session (its `$usr = Auth::user()` is assigned and
     * never read, measured in section 5 of that script), so it works from a test body with nobody
     * signed in.
     *
     * WHAT IT DELIBERATELY DOES NOT REPRESENT, because this is where the residual risk is: a
     * database with **no `super admin` ROLE ROW**. `addNewData()` grants under a null guard
     * (`if ($superadminRole && ! $superadminRole->hasPermission($op))`), so where that row is
     * absent the grant is a silent no-op, nothing repairs it, and every permission-first operator
     * gate closes permanently. Section 4 of the script measures that state too. Use
     * `makePlatformAdmin()` ALONE to represent it -- it is the honest fixture for that case, not a
     * broken one.
     *
     * NOT FOLDED INTO `makePlatformAdmin()`. 264 test files call that helper and most of them are
     * about refusing someone; silently handing every one of them 29 permissions would change what
     * a great many assertions mean. This is the same reasoning, and the same shape, as
     * `grantMerchantGlobalRole()` below.
     *
     * ONE SIDE EFFECT TO KNOW BEFORE YOU USE THIS IN A TEST THAT ALSO HAS A MERCHANT.
     * `addNewData()` does not only grant to the `super admin` role: it also grants about a hundred
     * names to the role named **`admin`**, the global merchant role, under the same null guard. So
     * if a role called `admin` exists when you call this -- because the test used
     * `grantMerchantGlobalRole()` or `makeGlobalAdminRole()` -- the MERCHANT in that test becomes
     * far more powerful than `makeMerchant()` left them, and a refusal assertion about that
     * merchant can then pass or fail for a reason that has nothing to do with the code under test.
     * Harmless where no such role exists, which is the case for `makeTenant()` alone; if you need
     * both, assert the merchant's own permissions as a premise rather than assuming them.
     */
    protected function grantOperatorGlobalRole(User $operator): User
    {
        $role = \App\Models\Role::where('name', 'super admin')->first()
            ?: \App\Models\Role::forceCreate([
                'name' => 'super admin',
                'display_name' => 'super admin',
                'guard_name' => 'web',
                'created_by' => 0,
                'store_id' => null,
            ]);

        if (! $operator->hasRole($role->name)) {
            $operator->addRole($role);
        }

        /* THE PRODUCTION MECHANISM, called rather than imitated. */
        \App\Models\Utility::addNewData();

        $operator->flushCache();

        return User::find($operator->id);
    }

    /**
     * A merchant tenant owner: type='admin', so creatorId() returns their own
     * id and they are the root of their own tenant.
     */
    protected function makeMerchant(array $attributes = []): User
    {
        return User::factory()->create(array_merge([
            'type' => 'admin',
            'created_by' => 1,
            'is_active' => 1,
            'email_verified_at' => now(),
        ], $attributes));
    }

    /**
     * A staff member inside a merchant's tenant: creatorId() resolves to the
     * owning admin via created_by.
     */
    protected function makeStaff(User $owner, array $attributes = []): User
    {
        return User::factory()->create(array_merge([
            'type' => 'staff',
            'created_by' => $owner->id,
            'current_store' => $owner->current_store,
            'is_active' => 1,
            'email_verified_at' => now(),
        ], $attributes));
    }

    protected function makeStore(User $owner, array $attributes = []): Store
    {
        $store = Store::create(array_merge([
            'name' => 'Store ' . $owner->id . '-' . $this->uniqueFixtureRef(),
            'email' => 'store' . $this->uniqueFixtureRef() . '@example.test',
            'theme_id' => 'stylique',
            'slug' => 'store-' . $owner->id . '-' . $this->uniqueFixtureRef(),
            'created_by' => $owner->id,
            'is_active' => 1,
        ], $attributes));

        return $store;
    }

    /**
     * A merchant plus their store, with current_store already pointing at it.
     *
     * @return array{0: User, 1: Store}
     */
    protected function makeTenant(): array
    {
        $merchant = $this->makeMerchant();
        $store = $this->makeStore($merchant);

        $merchant->current_store = $store->id;
        $merchant->save();

        return [$merchant->fresh(), $store];
    }

    /**
     * A UNIQUE FIXTURE REFERENCE THAT CANNOT SPELL THE EPOCH. `uniqid()` is eight hex digits of the clock followed by five of the microseconds,
     * and about 1 value in 8,000 contains the four characters `1970` (simulated, 4,000,000 draws). Tests assert that a whole rendered PAGE
     * contains no `1970` (the epoch printed for a missing date, F19: OrderGridCardRendersTheDateTest), and that page prints the order reference
     * and the store name. One full-suite run failed that assertion. The failing page was not kept, so this is ONE SUFFICIENT CAUSE shown by
     * mechanism, not the cause shown by capture: a reference shaped like `ORD-6a0c1970abcde` (an example, not the captured value) fails it
     * every time. It was not the only way that page could say `1970` -- the layout prints `time()` in six stylesheet links, and a Unix time
     * reads `...1970...` 3 seconds in 10,000 -- which is why OrderGridCardRendersTheDateTest now reads the card and not the page.
     * A fixture must not be able to cause the defect the test hunts for.
     *
     * Every random-looking string that a fixture helper puts on a page goes through here: the order reference and the store's name, email and
     * slug. The candidate source is a separate method so that a test can hand it a reference that spells the epoch and watch it be refused;
     * `SecurityTestCaseFixtureTest` does, because a statistical test of `uniqid()` itself cannot fail on demand.
     */
    protected function uniqueFixtureRef(): string
    {
        do {
            $ref = $this->nextFixtureRefCandidate();
        } while (str_contains($ref, '1970'));

        return $ref;
    }

    protected function nextFixtureRefCandidate(): string
    {
        return uniqid();
    }

    protected function makeOrder(Store $store, array $attributes = []): Order
    {
        // CROSS-AGENT DEPENDENCY. App\Models\Order has a `creating` hook that
        // writes orders.currency_code and orders.currency_symbol, but NO
        // migration declares either column, so on a from-zero sqlite schema
        // every Order insert fails with "table orders has no column named
        // currency_code". Undeclared columns, same class as the missing
        // audit_logs table. Declaring them is the schema agent's increment and
        // the Order model belongs to the commerce agent, so these tests are
        // written now and skip until that lands.
        foreach (['currency_code', 'currency_symbol'] as $column) {
            if (!\Illuminate\Support\Facades\Schema::hasColumn('orders', $column)) {
                $this->markTestSkipped(
                    "BLOCKED: orders.{$column} is written by App\\Models\\Order's creating "
                    . 'hook but is declared by no migration, so no Order row can be '
                    . 'inserted (cross-agent dependency -- schema + commerce agents).'
                );
            }
        }

        return Order::create(array_merge([
            'product_order_id' => 'ORD-' . $this->uniqueFixtureRef(),
            'order_date' => now(),
            'customer_id' => 0,
            'is_guest' => 1,
            'product_json' => '[]',
            'final_price' => 100,
            'payment_type' => 'cod',
            'payment_status' => 'Unpaid',
            'delivered_status' => 0,
            'store_id' => $store->id,
        ], $attributes));
    }

    /**
     * A role owned by a tenant. store_id is NOT null, which matters: RolePolicy
     * deliberately refuses to edit a role whose store_id is null, because that
     * is the shape of the shared global `admin` role.
     */
    protected function makeRole(User $owner, Store $store, string $name, array $attributes = []): Role
    {
        // forceCreate, NOT create. App\Models\Role sets `public $guarded = []`
        // but extends Laratrust\Models\Role, which declares a NON-EMPTY
        // `protected $fillable = ['name','display_name','description']`. A
        // non-empty inherited $fillable takes precedence in
        // Model::isFillable(), so store_id, created_by and guard_name are NOT
        // mass-assignable and Role::create() would silently drop them.
        // Verified directly: isFillable('store_id') === false.
        return Role::forceCreate(array_merge([
            'name' => $name,
            'display_name' => $name,
            'guard_name' => 'web',
            'created_by' => $owner->creatorId(),
            'store_id' => $store->id,
        ], $attributes));
    }

    /**
     * Give a user a real Laratrust role carrying a permission, so that a test
     * can isolate the OWNERSHIP defect from the permission defect.
     */
    protected function grantPermission(User $user, string $permission): Role
    {
        $p = \App\Models\Permission::firstOrCreate(
            ['name' => $permission],
            ['display_name' => $permission]
        );

        $role = Role::where('name', 'granted-role-' . $user->id)->first();

        if (!$role) {
            // forceCreate -- see makeRole() for why create() drops store_id.
            $role = Role::forceCreate([
                'name' => 'granted-role-' . $user->id,
                'display_name' => 'Granted Role',
                'guard_name' => 'web',
                'created_by' => $user->creatorId(),
                'store_id' => $user->current_store,
            ]);
        }

        $role->givePermission($p);

        if (!$user->hasRole($role->name)) {
            $user->addRole($role);
        }

        $user->flushCache();

        return $role;
    }

    /**
     * Skip a test when a table it depends on is not declared by any migration.
     *
     * CROSS-AGENT DEPENDENCY. `audit_logs` is one of the undeclared tables: the
     * App\Models\AuditLog model exists and is already called from
     * UserController, but no migration creates the table, so on a from-zero
     * sqlite schema any code path reaching AuditLog::record() fails with
     * "no such table". Declaring it is Agent 2's increment. These tests are
     * written now and become live the moment that migration lands -- they are
     * skipped rather than deleted so the dependency stays visible.
     */
    /**
     * ASSERT THAT GATE F'S MIGRATION IS PRESENT. It does not create anything, and the name says so
     * since 2026-11-02 (it was `requireCurrencyRatesStandIn`).
     *
     * WHAT USED TO BE HERE, AND WHY ITS REMOVAL IS THE POINT. This method built the table itself,
     * behind `if (! Schema::hasTable(...))`, because the table was declared by no migration. That
     * fallback is DELETED rather than left dead. It was a loaded gun: it declared COLUMNS ONLY,
     * with none of production's unique keys or foreign keys, so if the real migration were ever
     * reverted or renamed this suite would have gone GREEN against a fabricated money schema --
     * the exact failure GATE F exists to prevent. And `GateFSchemaContainmentTest` could not see
     * it, because a `Schema::create()` inside a test is not a discoverable migration.
     *
     * The structure now comes from the migration, measured against a restored copy of production
     * and recorded in `docs/GATE-F-VERIFIED-SCHEMA.md` section 2. A missing table is reported as a
     * missing table.
     */
    protected function assertCurrencyRatesIsMigrated(): void
    {
        $this->assertTrue(
            \Illuminate\Support\Facades\Schema::hasTable('currency_rates'),
            '`currency_rates` is missing from a database built by this repository\'s migrations. '
            . 'GATE F declared it on 2026-11-02 with a structure measured against a restored '
            . 'copy of production, so this means the migration has been reverted or renamed. '
            . 'Do NOT answer this by creating the table here: a Schema::create() in a test is '
            . 'not a discoverable migration, carries none of production\'s unique keys or '
            . 'foreign keys, and would make this suite green against a fabricated money schema.'
        );

    }

    protected function requireTable(string $table): void
    {
        if (!\Illuminate\Support\Facades\Schema::hasTable($table)) {
            $this->markTestSkipped(
                "BLOCKED: the `{$table}` table is not declared by any migration "
                . '(cross-agent dependency -- see Agent 2 schema work).'
            );
        }
    }

    /**
     * The shared global `admin` role as PermissionTableSeeder creates it: a
     * null store_id, shared by every self-registered merchant.
     */

    /**
     * Give the merchant the GLOBAL `admin` role, carrying the named permissions — which is what
     * production does and what `makeMerchant()` does not.
     *
     * WHY THIS IS NEEDED, AND WHY IT IS A FIXTURE FIX AND NOT A GATE WEAKENING. Both
     * `RegisteredUserController:182` and `StoreController:387` hand every merchant
     * `Role::where('name','admin')->first()` — a role whose `store_id` is NULL, created once by
     * `PermissionTableSeeder`. `makeMerchant()` creates a `User` with `type => 'admin'` and no role
     * at all, so a test merchant holds NO permissions. That was invisible while the admin API had
     * no permission gate; the S2 repair made it visible, and these fixtures are what moved, not
     * the behaviour.
     *
     * `MerchantPermissions::names()` keeps the NULL-store arm specifically so this global role
     * belongs to the merchant in every store — the class docblock records that
     * `test_a_merchant_keeps_their_permissions_in_every_store` fails without it.
     */
    protected function grantMerchantGlobalRole(User $merchant, array $permissions = ['Manage Customer']): User
    {
        $role = \App\Models\Role::where('name', 'admin')->whereNull('store_id')->first()
            ?: $this->makeGlobalAdminRole();

        foreach ($permissions as $name) {
            $role->givePermission(\App\Models\Permission::firstOrCreate(
                ['name' => $name],
                ['display_name' => $name]
            ));
        }

        if (! $merchant->hasRole($role->name)) {
            $merchant->addRole($role);
        }
        $merchant->flushCache();

        return User::find($merchant->id);
    }

    protected function makeGlobalAdminRole(): Role
    {
        return Role::forceCreate([
            'name' => 'admin',
            'display_name' => 'admin',
            'guard_name' => 'web',
            'created_by' => null,
            'store_id' => null,
        ]);
    }

    /**
     * SWITCH A RELAY PAYMENT CHANNEL ON FOR A STORE. `GAP-389`.
     *
     * A PREMISE, NOT A CONVENIENCE. Since `GAP-389` closed, FOUR order writers refuse a
     * `payment_type` naming a channel the store has never enabled — `PaymentController::whatsapp()`
     * (behind `POST {storeSlug?}/whatsapp` and `/telegram`), `PaymentController::getProductStatus()`
     * (the generic storefront gateway return), `Api\ApiController::ordersave()` and
     * `Api\ApiController::place_order()` (`POST api/{slug}/place-order` and `place-order-guest`) —
     * the business rule the owner approved on 2026-11-30. So a fixture that drives ANY of those
     * doors is a fixture for a merchant who OFFERS the channel, and it has to say so, exactly as a
     * fixture that drives a stock path says `stock_management => on`.
     *
     * DELIBERATELY NOT IN `makeTenant()`. Over five hundred test files call that helper and almost
     * none of them is about a relay checkout; seeding two payment-method rows into every one of
     * them would make "this store offers WhatsApp" an invisible property of the whole suite, and
     * `RelayChannelOrderGateTest`'s refusal cases need a store that offers neither. Each relay
     * fixture calls this by name instead, so the premise is visible in the file that depends on it.
     *
     * NO EXISTING FIXTURE NEEDED THIS WHEN DOOR 4 CLOSED, AND THAT WAS CHECKED RATHER THAN HOPED:
     * not one test in the suite posts a relay `payment_type` to `api/{slug}/place-order` — the relay
     * spellings elsewhere in `tests/` reach the WEB writer or a stored `request_data` checkout
     * state, which are doors 1 and 3. Had one existed it would have been made to say so here rather
     * than left red.
     *
     * WRITTEN THROUGH `Setting::putForStore()`, the canonical store-scoped writer: it goes through
     * the model, so the `Cachable` read the handler performs is flushed by the write (a raw
     * `DB::table()->insert()` would leave `Utility::GetValueByName()` serving the pre-write set for
     * the rest of the test under `CACHE_STORE=array`), and it lands on the row the readers serve.
     *
     * @param  \App\Models\Store  $store
     * @param  string  $channel  'whatsapp' or 'telegram'
     * @param  string  $value    the stored flag; only the literal 'on' enables the channel
     */
    protected function enableRelayChannel($store, string $channel = 'whatsapp', string $value = 'on'): void
    {
        /* A misspelled channel would write a setting named '' and the fixture would look enabled
           while enabling nothing — the silently-wrong premise this helper exists to make visible. */
        $this->assertContains($channel, \App\Support\Commerce\RelayChannel::CHANNELS,
            'enableRelayChannel() was given "' . $channel . '", which names no relay channel');

        \App\Models\Setting::putForStore(
            \App\Support\Commerce\RelayChannel::flagName($channel),
            $value,
            $store->id,
            $store->created_by
        );
    }
}
