<?php

namespace Tests\Feature\Security;

use App\Models\AddOnManager;
use App\Models\User;
use App\Support\ModuleRouteManifest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;

/**
 * `P1-SEC-76` — THE AUTHENTICATED MODULE ROUTES THAT ACT ON A ROW BY ID, EXECUTED.
 * =================================================================================================
 *
 * The security queue carried this as *"LEADS, READ AND NOT EXECUTED ... Not started"*: 75
 * authenticated module routes whose handler body looks a row up by id and mentions none of the
 * tenant markers. `map-module-id-lookups.py` prints the list and says in every line that **a lead is
 * not a finding**, and its header names the two ways it over-reports — a handler that reads platform
 * data on purpose, and a route another host guard already covers.
 *
 * -------------------------------------------------------------------------------------------------
 *  THE ARITHMETIC, BECAUSE IT IS THE WHOLE METHOD AND IT WENT WRONG TWICE FIRST
 * -------------------------------------------------------------------------------------------------
 *
 *   75 leads
 *   -64 already answered by SOME host guard's own route table
 *   ---
 *   11 unanswered
 *   - 1 REFUTED: LynomiaChat's operator surface (below)
 *   ---
 *   10 real handlers -> 25 ROUTE ROWS, which are the manifest entries this file asserts
 *
 * **The 64 took two attempts and both failures were the same mistake in the same direction.** The
 * first cross-check asked whether the lead's booted route carried a guard in its MIDDLEWARE STACK;
 * every one of the eight host guards is in the global `web` group, so the answer was "all 75
 * covered" — a safe set so wide it was useless. The second asked whether `ModuleRouteManifest`
 * carried a rule, and reported 22 uncovered, because `ModuleRouteManifest::ADMINISTRATIVE` is ONE
 * guard's table and nine other guards keep their own: `BundleProductMemberOwnershipGuard`'s docblock
 * says in terms that *"`ModuleResourceOwnershipGuard`'s ten `bundleproduct` entries answer the ROW
 * question"*, so the six BundleProduct leads were already shut. Only the UNION of every guard's
 * route table is the safe set, and it is read by reflection over the class constants rather than by
 * grepping PHP — `docs/architecture/tools/README.md`'s rule, from the comment census that put a
 * scoped-model count at 6 against a real 11.
 *
 * -------------------------------------------------------------------------------------------------
 *  THE ONE THAT IS REFUTED, AND WHY IT MUST STAY REFUTED
 * -------------------------------------------------------------------------------------------------
 *
 * `POST super-admin/lynomia-integration/links/{link}/reauthenticate` does
 * `LynomiaStoreLink::find($link)` with no tenant predicate, which is exactly the flagged shape. Its
 * route group is `PlatformOperatorOnly`, and the group's own comment says why: *"Approving a
 * workspace claim grants access to a merchant's communication data, so it is an operator act, not a
 * permission a merchant role could be granted."* Re-keying any store's link is the operator's job.
 * A tenancy rule there would break the surface rather than protect it, so this file asserts the
 * OPERATOR GATE instead — if that group ever loses it, the premise case goes red and says so.
 *
 * -------------------------------------------------------------------------------------------------
 *  25 ROUTE ROWS FROM 10 HANDLERS: THE CENSUS-SPELLING LESSON, AGAIN
 * -------------------------------------------------------------------------------------------------
 *
 * The mapper flags a route only when the handler BODY matches its heuristic, so on a
 * `Route::resource` it reported `destroy` and said nothing about `update` on the same uri. Two of
 * those silent `update` handlers are live writers:
 *
 *   - `RecentlyViewedProductsController@update` sets `product_id` from the request **and**
 *     `store_id = getCurrentStore()`, so it does not merely edit another store's row — it MOVES
 *     that row into the caller's own tenant, where no `store_id` predicate anywhere will notice.
 *   - `SideMenuController@update` writes a foreign menu row with its permission check commented out
 *     (`// if (auth()->user() && auth()->user()->isAbleTo('Edit Sidebar Menus')) {`), as does
 *     `@destroy`, which then deletes every child row matching `parent_id`.
 *
 * The rest (`show`, BackupRestore's and ReviewReminder's `update`) are stubs TODAY. They carry a
 * rule anyway: the question "is this row yours" is right whatever the body does, a stub is one
 * vendor update away from being a writer, and an unlisted verb is precisely what a later census
 * reports as a fresh finding.
 *
 * -------------------------------------------------------------------------------------------------
 *  TWO TABLE SHAPES, SO TWO RULES
 * -------------------------------------------------------------------------------------------------
 *
 * Eight of the ten tables carry `store_id`, so `store-row:<table>:<param>` answers them. The two
 * Helpdesk SETUP tables do not: `helpdesk_statuses` and `helpdesk_categories` are
 * `$table->integer('created_by')` and no `store_id` at all. Pointed at them `store-row:` would
 * select a column that does not exist, `readRowStore()` would answer *'unreadable table'*, and every
 * caller but the operator would be refused — a LOCKOUT rather than a tightening, the same failure
 * `ownsStoreRow()` records for `stores`. Hence the new `tenant-row:<table>:<param>`, which compares
 * `created_by` through the same `sameTenant()` predicate the campaign and ticket rules already use.
 * Both directions of it are asserted here, because a rule that refuses everybody looks identical to
 * a rule that works until somebody drives their own row.
 */
class ModuleIdLookupLeadsAreClosedTest extends SecurityTestCase
{
    use RefreshDatabase;
    use \Tests\Support\ScansPhpMethods;

    /**
     * Every route row this change declares, with the rule it declares.
     *
     * Written out rather than derived from the manifest: a test that reads the table it is checking
     * passes whatever the table says, which is the shape of a census that measures itself.
     *
     * @var array<string,string>
     */
    private const DECLARED = [
        'DELETE backuprestore/{backuprestore}' => 'store-row:backup_restore_logs:backuprestore',
        'GET backuprestore/{backuprestore}' => 'store-row:backup_restore_logs:backuprestore',
        'PATCH backuprestore/{backuprestore}' => 'store-row:backup_restore_logs:backuprestore',
        'PUT backuprestore/{backuprestore}' => 'store-row:backup_restore_logs:backuprestore',
        'DELETE delete-status/{id}' => 'tenant-row:helpdesk_statuses:id',
        'GET edit-status/{id}' => 'tenant-row:helpdesk_statuses:id',
        'DELETE helpdesk/delete-category/{id}' => 'tenant-row:helpdesk_categories:id',
        'GET helpdesk/edit-category/{id}' => 'tenant-row:helpdesk_categories:id',
        'GET iframe/{id}' => 'store-row:side_menus_option:id',
        'DELETE order-review-reminder/{order_review_reminder}' => 'store-row:order_reviews:order_review_reminder',
        'GET order-review-reminder/{order_review_reminder}' => 'store-row:order_reviews:order_review_reminder',
        'PATCH order-review-reminder/{order_review_reminder}' => 'store-row:order_reviews:order_review_reminder',
        'PUT order-review-reminder/{order_review_reminder}' => 'store-row:order_reviews:order_review_reminder',
        'DELETE recently-view/{recently_view}' => 'store-row:recently_viewed_products:recently_view',
        'GET recently-view/{recently_view}' => 'store-row:recently_viewed_products:recently_view',
        'PATCH recently-view/{recently_view}' => 'store-row:recently_viewed_products:recently_view',
        'PUT recently-view/{recently_view}' => 'store-row:recently_viewed_products:recently_view',
        'DELETE reviewreminder/{reviewreminder}' => 'store-row:order_reviews:reviewreminder',
        'GET reviewreminder/{reviewreminder}' => 'store-row:order_reviews:reviewreminder',
        'PATCH reviewreminder/{reviewreminder}' => 'store-row:order_reviews:reviewreminder',
        'PUT reviewreminder/{reviewreminder}' => 'store-row:order_reviews:reviewreminder',
        'DELETE sidemenu/{sidemenu}' => 'store-row:side_menus_option:sidemenu',
        'GET sidemenu/{sidemenu}' => 'store-row:side_menus_option:sidemenu',
        'PATCH sidemenu/{sidemenu}' => 'store-row:side_menus_option:sidemenu',
        'PUT sidemenu/{sidemenu}' => 'store-row:side_menus_option:sidemenu',
    ];

    /**
     * module => [composer package name, a uri its routes must register, that uri's verb, the
     *            permissions the vendored handlers behind it check]
     *
     * THE PERMISSION LIST IS NOT DECORATION — WITHOUT IT EVERY CASE BELOW PASSES FOR THE WRONG
     * REASON, IN BOTH DIRECTIONS. Each vendored handler opens with its own
     * `isAbleTo('<permission>')` and answers a redirect-with-error when the caller lacks it. A
     * fixture merchant holds no roles, so:
     *
     *   - a cross-tenant case would assert *"the foreign row is still there"* against a handler
     *     that refused on the PERMISSION and never reached the guard — green whether or not the
     *     rule exists, which is CLAUDE.md §1's *"a handler-level check behind an abort()ing
     *     middleware is invisible to an HTTP test"* arriving from the other side; and
     *   - the no-lockout controls would assert *"the caller's OWN row was deleted"* and fail
     *     against a perfectly good rule. That is not a hypothesis: `backup&restore delete` is
     *     exactly how `test_a_merchant_can_still_delete_their_own_backup_log` first went red, with
     *     the guard admitting the call and the handler refusing it two lines later.
     *
     * Granting them leaves the guard as the ONLY thing in the request that can refuse, which is
     * the only configuration in which either direction measures the rule.
     *
     * `SidebarCustomization` is deliberately empty: `destroy()` and `iFrameData()` have their
     * permission checks COMMENTED OUT, which is the finding, and
     * `test_the_vendored_handlers_ask_no_owner` asserts that rather than assuming it.
     */
    private const MODULES = [
        'BackupRestore' => ['backup-restore', '/backuprestore/1', 'DELETE', ['backup&restore delete']],
        'ReviewReminder' => ['review-reminder', '/reviewreminder/1', 'DELETE', ['Delete Order Reviews']],
        'RecentlyViewedProducts' => ['recently-viewed-products', '/recently-view/1', 'DELETE', ['Edit Recently Viewed Product']],
        'SidebarCustomization' => ['sidebar-customization', '/sidemenu/1', 'DELETE', []],
        'Helpdesk' => ['helpdesk', '/delete-status/1', 'DELETE', [
            'Delete Helpdesk Status', 'Edit Helpdesk Status',
            'Delete Helpdesk Category', 'Edit Helpdesk Category',
        ]],
    ];

    // ═══════════════════════════════════════════════════════════════════════════════ THE FIXTURE

    private function enableModule(string $module): void
    {
        [$package, $uri, $verb] = self::MODULES[$module];


        AddOnManager::create([
            'module' => $module,
            'name' => $module,
            'monthly_price' => 0,
            'yearly_price' => 0,
            'is_enable' => 1,
            'package_name' => $package,
        ]);

        Cache::flush();

        $provider = new \App\Providers\PackageServiceProvider($this->app);
        $loadAddons = new \ReflectionMethod($provider, 'loadAddons');
        $loadAddons->setAccessible(true);
        $loadAddons->invoke($provider, [$module]);

        foreach (glob(base_path("packages/workdo/{$module}/src/database/migrations/*.php")) ?: [] as $file) {
            (require $file)->up();
        }

        $this->assertNotNull(
            Route::getRoutes()->match(\Illuminate\Http\Request::create($uri, $verb)),
            "premise: {$module}'s routes are registered, without which every row assertion below "
            . 'would be satisfied by a 404'
        );
    }

    private function entitle(User $owner, string $module): void
    {
        DB::table('user_active_modules')->insert([
            'user_id' => $owner->id, 'module' => $module,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        /*
         * `PlanModuleCheck` refuses an unentitled non-operator BEFORE the manifest rule is asked, so
         * without this premise every "the row did not change" assertion would be measuring the plan
         * gate and reporting the ownership rule as working.
         */
        $this->assertContains($module, ActivatedModule($owner->id),
            "the {$module} entitlement fixture did not take, so PlanModuleCheck refuses before the "
            . 'ownership rule is reached and every assertion below would hold either way');
    }

    /**
     * Hand the caller every permission the module's own handlers check.
     *
     * See the comment on `MODULES`. The assertion is the premise, not the grant: `grantPermission()`
     * builds a role and flushes the user's cache, and a merchant who still answers `false` to
     * `isAbleTo()` would send every case below to the handler's permission branch instead of the
     * guard.
     */
    private function permit(User $user, string $module): void
    {
        foreach (self::MODULES[$module][3] as $permission) {
            $this->grantPermission($user, $permission);
        }

        $user = User::find($user->id);

        foreach (self::MODULES[$module][3] as $permission) {
            $this->assertTrue($user->isAbleTo($permission),
                "the `{$permission}` fixture did not take, so {$module}'s handler refuses on its "
                . 'own permission check and every assertion below would hold whether or not the '
                . 'ownership rule exists');
        }
    }

    /** @return array{attacker:User,victimStore:int,ownStore:int} */
    private function twoTenants(string $module): array
    {
        /* Burn store id 1: `getCurrentStore()` answers the literal 1 for an operator with an empty
           `current_store`, so a store under test that IS store 1 collapses distinct numbers. */
        $decoy = $this->makeMerchant();
        $this->makeStore($decoy);

        [, $victimStore] = $this->makeTenant();
        [$attacker, $attackerStore] = $this->makeTenant();

        $attacker = User::find($attacker->id);
        $this->entitle($attacker, $module);
        $this->permit($attacker, $module);

        $this->assertNotSame((int) $victimStore->id, (int) $attackerStore->id,
            'fixture: both tenants resolved to one store, so nothing cross-tenant is driven');

        return [
            'attacker' => $attacker,
            'victimStore' => (int) $victimStore->id,
            'ownStore' => (int) $attackerStore->id,
        ];
    }

    private function row(string $table, array $values): int
    {
        return (int) DB::table($table)->insertGetId($values + [
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function stored(string $table, int $id): ?object
    {
        return DB::table($table)->where('id', $id)->first();
    }

    // ══════════════════════════════════════════════════════════════════════════════ THE PREMISES

    /** The 25 rules are declared, and they are the rules this file's cases assume. */
    public function test_the_manifest_declares_every_route_row_this_change_closes(): void
    {
        foreach (self::DECLARED as $key => $rule) {
            $this->assertSame($rule, ModuleRouteManifest::ADMINISTRATIVE[$key] ?? null,
                "the manifest no longer carries `{$key}` as `{$rule}`, so the behavioural cases "
                . 'below measure something else. P1-SEC-76.');
        }

        $this->assertCount(25, self::DECLARED,
            'the declared set has changed size; re-read the lead map before trusting the '
            . 'arithmetic in this file\'s docblock');
    }

    /**
     * The two rule names are not interchangeable, and the tables are why.
     *
     * Asserted against the live schema after the migrations run, not against the migration text: a
     * migration's wording is not its column (`CLAUDE.md` §1), and this is the fact that decides
     * which of the two rules each table may take.
     */
    public function test_each_table_carries_the_marker_its_rule_names(): void
    {
        $this->enableModule('Helpdesk');

        foreach (['helpdesk_statuses', 'helpdesk_categories'] as $table) {
            $this->assertTrue(Schema::hasColumn($table, 'created_by'),
                "{$table} has no created_by, so `tenant-row:` reads a column that is not there");
            $this->assertFalse(Schema::hasColumn($table, 'store_id'),
                "{$table} now HAS store_id. `store-row:` would be the better rule and this file's "
                . 'reason for adding `tenant-row:` has gone — re-read it rather than switching.');
        }
    }

    /**
     * The same, for the eight that take `store-row:`.
     *
     * All four modules are loaded into ONE application, deliberately. The first draft called
     * `refreshApplication()` between them so each module arrived in a clean container; under
     * `RefreshDatabase` the SQLite database is `:memory:` and therefore lives on the PDO connection,
     * so rebuilding the application threw the schema away and the next `AddOnManager::create()`
     * reported *"no such table: add_on_managers"*. A test that tears down its own database between
     * assertions is not isolating anything.
     */
    public function test_the_store_keyed_tables_really_carry_store_id(): void
    {
        foreach ([
            'BackupRestore' => 'backup_restore_logs',
            'ReviewReminder' => 'order_reviews',
            'RecentlyViewedProducts' => 'recently_viewed_products',
            'SidebarCustomization' => 'side_menus_option',
        ] as $module => $table) {
            $this->enableModule($module);

            $this->assertTrue(Schema::hasColumn($table, 'store_id'),
                "{$table} has no store_id, so `store-row:` would answer 'unreadable table' and "
                . 'refuse every caller but the operator — a lockout, not a tightening');
        }
    }

    /**
     * And the vendored handlers really do take the row by a bare id and ask nothing.
     *
     * -------------------------------------------------------------------------------------------
     *  PER METHOD, NOT PER FILE — THE FIRST DRAFT ASKED THE WHOLE FILE AND GOT A TRUE ANSWER TO THE
     *  WRONG QUESTION
     * -------------------------------------------------------------------------------------------
     *
     * It asserted that the FILE contains no `getCurrentStore()`, carving out the one spelling it
     * knew about with a `str_replace` of `'$query->store_id  = getCurrentStore();'` — two spaces and
     * all. `RecentlyViewedProductsController` holds **eleven** store references, in `index()`,
     * `create()`, `store()`, `edit()` and `setting()`, every one of them correct and none of them in
     * `update()`; `SideMenuController` holds twenty-four. So the premise failed against handlers
     * that are exactly as this file describes them, and a carve-out list long enough to pass would
     * have been a dangerous-spellings list — CLAUDE.md §3's hazard, in the instrument.
     *
     * The claim was always about a METHOD: *this door looks its row up by a bare id and asks nobody
     * whose it is.* `ScansPhpMethods::methodsIn()` cuts the body with PHP's own tokeniser, which is
     * both the right scope and the comment strip the SidebarCustomization assertion below needs.
     */
    public function test_the_vendored_handlers_ask_no_owner(): void
    {
        /* file => [method => the bare lookup its body performs] */
        $doors = [
            'packages/workdo/BackupRestore/src/app/Http/Controllers/BackupRestoreController.php' => [
                'destroy' => 'BackupRestoreLog::find($id)',
            ],
            'packages/workdo/RecentlyViewedProducts/src/app/Http/Controllers/RecentlyViewedProductsController.php' => [
                'update' => 'RecentlyViewedProduct::find($id)',
            ],
            'packages/workdo/SidebarCustomization/src/app/Http/Controllers/SideMenuController.php' => [
                'destroy' => 'SideMenuOption::find($id)',
                'iFrameData' => 'SideMenuOption::find($id)',
            ],
        ];

        foreach ($doors as $file => $methods) {
            $bodies = [];

            foreach ($this->methodsIn($file) as $method) {
                $bodies[$method['name']] = $method['body'];
            }

            foreach ($methods as $method => $lookup) {
                $this->assertArrayHasKey($method, $bodies,
                    "{$file} no longer declares {$method}(); the route row for it is still in the "
                    . 'manifest and this premise can no longer check what it guards');

                $body = $bodies[$method];

                $this->assertStringContainsString($lookup, $body,
                    "{$file}::{$method}() no longer looks the row up as `{$lookup}`; re-read it "
                    . "before trusting this file's framing");

                foreach (["where('store_id'", 'where("store_id"', "where('created_by'",
                    'where("created_by"', 'current_store'] as $predicate) {
                    $this->assertStringNotContainsString($predicate, $body,
                        "{$file}::{$method}() now narrows by `{$predicate}`. The vendor has added "
                        . 'an owner predicate, which is better than the guard — re-read the handler '
                        . 'and decide whether the manifest rule is still the right answer.');
                }
            }
        }

        /*
         * `update()`'s `getCurrentStore()` is a WRITE, and that is the whole severity of the
         * RecentlyViewedProducts door: the handler does not merely edit a foreign row, it stamps the
         * caller's own store onto it. A predicate assertion alone would read this as clean.
         */
        $this->assertMatchesRegularExpression(
            '/->store_id\s*=\s*getCurrentStore\(\)/',
            $this->bodyOf(
                'packages/workdo/RecentlyViewedProducts/src/app/Http/Controllers/RecentlyViewedProductsController.php',
                'update'
            ),
            "RecentlyViewedProductsController::update() no longer writes store_id from "
            . 'getCurrentStore(). The TRANSFER this file describes has gone; re-read the handler '
            . 'rather than assuming the rule still has the same job.'
        );

        /*
         * The two SidebarCustomization doors have their permission check COMMENTED OUT, which is
         * why the tokeniser is the right lens: with comments in, a grep for `isAbleTo` finds the
         * dead check and reads the surface as permission-gated.
         */
        foreach (['destroy', 'iFrameData'] as $method) {
            $this->assertStringNotContainsString('isAbleTo', $this->bodyOf(
                'packages/workdo/SidebarCustomization/src/app/Http/Controllers/SideMenuController.php',
                $method
            ), "SideMenuController::{$method}() now checks a permission in LIVE code. That is an "
             . "improvement, but this file's framing of it as unchecked needs re-reading, and so "
             . 'does MODULES\' empty permission list for SidebarCustomization.');
        }
    }

    /** One method's comment-free body, for an assertion that names a single door. */
    private function bodyOf(string $file, string $method): string
    {
        foreach ($this->methodsIn($file) as $found) {
            if ($found['name'] === $method) {
                return $found['body'];
            }
        }

        $this->fail("{$file} declares no {$method}()");
    }

    /** The refuted lead: the Lynomia operator surface keeps its operator gate. */
    public function test_the_lynomia_operator_route_is_refuted_rather_than_ruled(): void
    {
        $route = Route::getRoutes()->getByName('lynomia.admin.links.reauthenticate');

        $this->assertNotNull($route, 'the Lynomia operator route is gone; the refutation this file '
            . 'records no longer has a subject');
        $this->assertContains(\App\Http\Middleware\PlatformOperatorOnly::class, $route->gatherMiddleware(),
            'the Lynomia reauthenticate route LOST its PlatformOperatorOnly gate. That gate is the '
            . 'whole reason P1-SEC-76 lead 11 is refuted rather than fixed — without it the bare '
            . '`LynomiaStoreLink::find($link)` is reachable by a merchant.');

        $this->assertArrayNotHasKey(
            'POST super-admin/lynomia-integration/links/{link}/reauthenticate',
            ModuleRouteManifest::ADMINISTRATIVE,
            'a tenancy rule was added to the Lynomia OPERATOR surface. Re-keying any store\'s link '
            . 'is an operator act by design; a store-row rule there breaks the screen.'
        );
    }

    // ═══════════════════════════════════════════════════════════════ THE RULES REALLY BITE

    /** A foreign backup log cannot be deleted — and the handler deletes a FILE off disk too. */
    public function test_another_tenants_backup_log_cannot_be_deleted(): void
    {
        $this->enableModule('BackupRestore');
        $f = $this->twoTenants('BackupRestore');

        $victim = $this->row('backup_restore_logs', [
            'store_id' => $f['victimStore'], 'created_by' => 9999,
            'file_name' => 'victim.zip', 'type' => 'File',
        ]);

        $response = $this->actingAs($f['attacker'])->delete('/backuprestore/' . $victim);

        $this->assertNotSame(404, $response->status(),
            'the route does not exist, so the row assertion would be satisfied by a 404');
        $this->assertNotNull($this->stored('backup_restore_logs', $victim),
            "ANOTHER TENANT'S BACKUP LOG WAS DELETED. `BackupRestoreLog::find($"
            . "id)` with a permission and no store predicate — and the handler unlinks the file "
            . 'the row names, so the archive goes with it. P1-SEC-76.');
    }

    /** A foreign order review cannot be deleted, on either of the two uris that reach it. */
    public function test_another_tenants_order_review_cannot_be_deleted_by_either_route(): void
    {
        $this->enableModule('ReviewReminder');
        $f = $this->twoTenants('ReviewReminder');

        foreach (['/reviewreminder/', '/order-review-reminder/'] as $path) {
            $victim = $this->row('order_reviews', [
                'store_id' => $f['victimStore'], 'order_id' => 1, 'product_order_id' => 1,
            ]);

            $response = $this->actingAs($f['attacker'])->delete($path . $victim);

            $this->assertNotSame(404, $response->status(), "{$path} does not exist");
            $this->assertNotNull($this->stored('order_reviews', $victim),
                "ANOTHER TENANT'S ORDER REVIEW WAS DELETED through {$path}. The guard docblock "
                . "names ReviewReminder's review delete as covered, and these two RESOURCE routes "
                . 'reach the same handler by a different uri. P1-SEC-76.');
        }
    }

    /** A foreign recently-viewed row cannot be MOVED into the caller's store. */
    public function test_another_tenants_recently_viewed_row_cannot_be_taken_over(): void
    {
        $this->enableModule('RecentlyViewedProducts');
        $f = $this->twoTenants('RecentlyViewedProducts');

        $victim = $this->row('recently_viewed_products', [
            'store_id' => $f['victimStore'], 'product_id' => 1, 'customer_id' => 1,
        ]);

        $this->actingAs($f['attacker'])->put('/recently-view/' . $victim, ['product_id' => 2]);

        $after = $this->stored('recently_viewed_products', $victim);
        $this->assertNotNull($after, 'the fixture row vanished');
        $this->assertSame($f['victimStore'], (int) $after->store_id,
            "ANOTHER TENANT'S ROW WAS MOVED INTO THE CALLER'S STORE. `update()` writes "
            . '`store_id = getCurrentStore()`, so this is not an edit of a foreign row — it is a '
            . 'TRANSFER of it, after which no store_id predicate anywhere notices. P1-SEC-76.');
        $this->assertSame(1, (int) $after->product_id,
            "another tenant's recently-viewed row was repointed at the caller's product");
    }

    /** A foreign side-menu row cannot be deleted, and its children survive with it. */
    public function test_another_tenants_side_menu_cannot_be_deleted(): void
    {
        $this->enableModule('SidebarCustomization');
        $f = $this->twoTenants('SidebarCustomization');

        $parent = $this->row('side_menus_option', [
            'store_id' => $f['victimStore'], 'title' => 'Victim menu', 'name' => 'victim-menu',
            'menu_type' => 'mainmenu',
        ]);
        $child = $this->row('side_menus_option', [
            'store_id' => $f['victimStore'], 'title' => 'Victim child', 'name' => 'victim-child',
            'parent_id' => 'victim-menu',
        ]);

        $response = $this->actingAs($f['attacker'])->delete('/sidemenu/' . $parent);

        $this->assertNotSame(404, $response->status(), 'the sidemenu route does not exist');
        $this->assertNotNull($this->stored('side_menus_option', $parent),
            "ANOTHER TENANT'S SIDE MENU WAS DELETED. The permission check in `destroy()` is "
            . 'COMMENTED OUT, so `auth` was the only gate. P1-SEC-76.');
        $this->assertNotNull($this->stored('side_menus_option', $child),
            'the child rows went with the parent: `destroy()` deletes every row whose parent_id '
            . "matches the parent's name, so one foreign id takes a whole menu tree");
    }

    /** And a foreign side menu's iframe target is not served, which is the read half. */
    public function test_another_tenants_side_menu_iframe_is_not_served(): void
    {
        $this->enableModule('SidebarCustomization');
        $f = $this->twoTenants('SidebarCustomization');

        $victim = $this->row('side_menus_option', [
            'store_id' => $f['victimStore'], 'title' => 'Victim intranet', 'name' => 'victim-iframe',
            'window_type' => 'iframe', 'link' => 'https://victim.example/private',
        ]);

        $response = $this->actingAs($f['attacker'])->get('/iframe/' . $victim);

        $this->assertNotSame(404, $response->status(), 'the iframe route does not exist');
        $this->assertStringNotContainsString('victim.example/private', (string) $response->getContent(),
            "another tenant's embedded link reached the response body. `iFrameData()` has its "
            . 'permission check commented out as well. P1-SEC-76.');
    }

    // ═════════════════════════════════════════════════ THE NEW `tenant-row:` RULE, BOTH WAYS

    /** A foreign Helpdesk status cannot be deleted — the `created_by` half. */
    public function test_another_tenants_helpdesk_status_cannot_be_deleted(): void
    {
        $this->enableModule('Helpdesk');
        $f = $this->twoTenants('Helpdesk');

        $victim = $this->row('helpdesk_statuses', [
            'status_name' => 'Victim status', 'status_color' => '#000000', 'created_by' => 424242,
        ]);

        $response = $this->actingAs($f['attacker'])->delete('/delete-status/' . $victim);

        $this->assertNotSame(404, $response->status(), 'the delete-status route does not exist');
        $this->assertNotNull($this->stored('helpdesk_statuses', $victim),
            "ANOTHER TENANT'S HELPDESK STATUS WAS DELETED. `where('id', $"
            . "id)->first()` with a permission and nothing else, on a table with no store_id at "
            . 'all — which is why this needed `tenant-row:` and not `store-row:`. P1-SEC-76.');
    }

    /** A foreign Helpdesk category's edit form is not served. */
    public function test_another_tenants_helpdesk_category_form_is_not_served(): void
    {
        $this->enableModule('Helpdesk');
        $f = $this->twoTenants('Helpdesk');

        $victim = $this->row('helpdesk_categories', [
            'name' => 'Victim category', 'color' => '#000000', 'created_by' => 424242,
        ]);

        $response = $this->actingAs($f['attacker'])->get('/helpdesk/edit-category/' . $victim);

        $this->assertNotSame(404, $response->status(), 'the edit-category route does not exist');
        $this->assertStringNotContainsString('Victim category', (string) $response->getContent(),
            "another tenant's helpdesk category name reached the response body");
    }

    // ══════════════════════════════════════════════════════════ THE CONTROLS: NO LOCKOUT

    /**
     * `tenant-row:` admits the caller's OWN row.
     *
     * Without this the refusal above is indistinguishable from a rule that refuses everybody, which
     * is the failure mode `ownsStoreRow()`'s `stores` branch exists to avoid and the one a new rule
     * is most likely to arrive with.
     */
    public function test_a_merchant_can_still_delete_their_own_helpdesk_status(): void
    {
        $this->enableModule('Helpdesk');
        $f = $this->twoTenants('Helpdesk');

        $own = $this->row('helpdesk_statuses', [
            'status_name' => 'My status', 'status_color' => '#ffffff',
            'created_by' => (int) $f['attacker']->creatorId(),
        ]);

        $response = $this->actingAs($f['attacker'])->delete('/delete-status/' . $own);

        $this->assertNotSame(403, $response->status(),
            'the new rule refused a merchant their OWN helpdesk status — a lockout, not a '
            . 'tightening');
        $this->assertNull($this->stored('helpdesk_statuses', $own),
            'the merchant\'s own status was not deleted, so `tenant-row:` is refusing everything '
            . 'rather than refusing a foreign row');
    }

    /** And `store-row:` still admits the caller's own backup log, in the same run. */
    public function test_a_merchant_can_still_delete_their_own_backup_log(): void
    {
        $this->enableModule('BackupRestore');
        $f = $this->twoTenants('BackupRestore');

        $own = $this->row('backup_restore_logs', [
            'store_id' => $f['ownStore'], 'created_by' => (int) $f['attacker']->id,
            'file_name' => 'mine.zip', 'type' => 'File',
        ]);

        $response = $this->actingAs($f['attacker'])->delete('/backuprestore/' . $own);

        $this->assertNotSame(403, $response->status(),
            'the rule refused a merchant their own backup log');
        $this->assertNull($this->stored('backup_restore_logs', $own),
            'the merchant\'s own backup log was not deleted, so the rule refuses everything');
    }

    /** The operator is admitted to a foreign row, as every ownership rule here provides. */
    public function test_the_operator_is_not_refused_a_foreign_side_menu(): void
    {
        $this->enableModule('SidebarCustomization');
        $f = $this->twoTenants('SidebarCustomization');

        $victim = $this->row('side_menus_option', [
            'store_id' => $f['victimStore'], 'title' => 'Platform menu', 'name' => 'platform-menu',
        ]);

        $this->satisfyUpdaterGate();
        $operator = $this->makeMerchant(['type' => 'super admin']);

        $response = $this->actingAs($operator)->delete('/sidemenu/' . $victim);

        $this->assertNotSame(403, $response->status(),
            'the operator was refused a side-menu row. Every ownership rule in this guard tests '
            . 'the operator FIRST, because Laratrust has no super-admin bypass and the operator '
            . 'holds no merchant role.');
    }
}
