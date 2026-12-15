<?php

/**
 * GAP-460 -- DOES THE SEEDED PLATFORM OPERATOR HOLD `Edit User`?
 * =================================================================================================
 *
 * THE QUESTION. `App\Policies\StorePolicy::administerIdentity()`'s first limb is
 * `if (! $actor->isAbleTo('Edit User')) return false;`, placed BEFORE the operator test by the
 * owner's least-privilege decision of 2026-11-10. CLAUDE.md's most emphatic authorization rule is
 * that `isAbleTo()` ALONE refuses the platform operator, because there is no super-admin bypass and
 * operator status is a string comparison on `users.type`. So: is that limb a lockout in a real,
 * seeded, production-like database, or only in the test fixture?
 *
 * WHY THIS IS A SCRIPT AND NOT A PHPUNIT TEST. Two reasons, and the first is the decisive one.
 *
 *   1. THE SUITE CANNOT ASK THIS QUESTION AT ALL. The Feature suite runs under `RefreshDatabase`
 *      with the seeders OFF, and its operator fixture is `SecurityTestCase::makePlatformAdmin()` --
 *      a bare `User` row with `type => 'super admin'`, no role and no permission. "What does a
 *      SEEDED database answer" is therefore not a question any test in this repository is able to
 *      put, whatever its assertions say. Running the real seeder inside a test would also leave
 *      `.github/known-test-outcomes.json` describing a different suite.
 *   2. A conditionally-skipped test (no MySQL -> skip) would break that file's declared skip set,
 *      which is asserted in both directions.
 *
 * WHAT IT ESTABLISHES, BY EXECUTION:
 *
 *   A. the operator fixture the suite uses answers `isAbleTo('Edit User')` FALSE -- so the red
 *      `StoreAdministrationAuthorizationTest::test_the_platform_operator_can_still_administer_a
 *      _store` is a true reading of that fixture;
 *   B. what the SEEDED operator answers after `migrate` + the real seeder chain -- which is the
 *      claim this script exists to settle, and which cannot be inferred from (A);
 *   C. whether `database/seeders/PermissionTableSeeder.php` attaches any permission to the role
 *      named `super admin`, and BY WHICH MECHANISM -- the file contains no `givePermission()` of
 *      its own, so if the role ends up carrying permissions the grant came from somewhere else;
 *   D. what `Utility::addNewData()` does to that role when it is run a second time, and with
 *      nobody signed in (its `$usr = Auth::user()` is assigned and never read);
 *   E. the policy's own answer, `administerIdentity()` called directly, for the seeded operator --
 *      a direct call rather than an HTTP request, because a refusal here is a 302 and a success is
 *      a 302 (CLAUDE.md: the same status, opposite facts);
 *   F. the ONE state in which the seeded operator IS refused, if such a state exists, stated
 *      exactly rather than as "production is fine".
 *
 * HOW TO RUN. It creates and drops its own throwaway database and touches nothing else. On this
 * machine `root` authenticates over the unix socket, so a PDO over 127.0.0.1 answers
 * "Access denied" -- that is not a permissions problem, it is the wrong transport:
 *
 *   service mariadb start
 *   GAP460_MYSQL_DATABASE=gap460_verify \
 *   php tests/Support/Security/bin/verify-operator-edit-user-grant-on-mysql.php
 *
 * NEVER POINT IT AT THE DEVELOPMENT OR PRODUCTION SERVER: it issues CREATE DATABASE and DROP
 * DATABASE, and it refuses a database whose name does not say `verify`.
 *
 * Exit 0 = every check held. Exit 1 = a check failed. Exit 2 = a precondition was not met, which is
 * NOT the same as a passing run and must not be read as one.
 */

require __DIR__ . '/../../../../vendor/autoload.php';

$app = require_once __DIR__ . '/../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

/*
 * `cache.default` is forced to `array` for the same reason as the ten harnesses listed in
 * `GAP-1405`: the model cache flushes on any `User` write through the `database` store, whose
 * `connection` is unset, so it falls back to the DEFAULT connection and died on the GITIGNORED
 * `database/database.sqlite`. This script was never invoked by the runner at all (`GAP-460`), so
 * the dependency had never been exercised.
 */
config(['cache.default' => 'array']);

use App\Models\Permission;
use App\Models\Role;
use App\Models\Store;
use App\Models\User;
use App\Models\Utility;
use App\Policies\StorePolicy;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

$database = getenv('GAP460_MYSQL_DATABASE') ?: 'gap460_verify';

if (! preg_match('/verify/i', $database)) {
    fwrite(STDERR, "Refusing a database whose name does not say it is throwaway: {$database}\n");
    exit(2);
}

$socket = getenv('GAP460_MYSQL_SOCKET');
if ($socket === false || $socket === '') {
    foreach (['/run/mysqld/mysqld.sock', '/var/run/mysqld/mysqld.sock', '/tmp/mysql.sock'] as $candidate) {
        if (file_exists($candidate)) { $socket = $candidate; break; }
    }
}

$connection = [
    'driver' => 'mysql',
    'host' => getenv('GAP460_MYSQL_HOST') ?: '127.0.0.1',
    'port' => getenv('GAP460_MYSQL_PORT') ?: '3306',
    'unix_socket' => $socket ?: '',
    'database' => $database,
    'username' => getenv('GAP460_MYSQL_USERNAME') ?: 'root',
    'password' => getenv('GAP460_MYSQL_PASSWORD') ?: '',
    'charset' => 'utf8mb4',
    'collation' => 'utf8mb4_unicode_ci',
    'prefix' => '',
    'strict' => false,
];

$bootstrap = $connection;
$bootstrap['database'] = null;

config(['database.connections.gap460_bootstrap' => $bootstrap]);
config(['database.connections.gap460' => $connection]);

$checks = 0;
$failures = 0;

function check(string $what, bool $ok, string $detail = ''): void
{
    global $checks, $failures;
    $checks++;
    if ($ok) { echo "  ok    {$what}\n"; return; }
    $failures++;
    echo "  FAIL  {$what}" . ($detail !== '' ? " -- {$detail}" : '') . "\n";
}

/** Read the grant back rather than asserting it: Laratrust caches, and `Role` is NOT Cachable. */
function roleHolds(string $roleName, string $permission): bool
{
    $role = Role::where('name', $roleName)->first();

    if (! $role) { return false; }

    return DB::table('permission_role')
        ->join('permissions', 'permissions.id', '=', 'permission_role.permission_id')
        ->where('permission_role.role_id', $role->id)
        ->where('permissions.name', $permission)
        ->exists();
}

/** `isAbleTo` off a FRESH instance with the cache flushed -- `User` IS Cachable. */
function freshlyAsks(int $userId, string $permission): bool
{
    Cache::flush();
    $u = User::find($userId);
    $u->flushCache();

    return User::find($userId)->isAbleTo($permission);
}

try {
    DB::connection('gap460_bootstrap')->statement("DROP DATABASE IF EXISTS `{$database}`");
    DB::connection('gap460_bootstrap')->statement(
        "CREATE DATABASE `{$database}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
    );
} catch (\Throwable $e) {
    fwrite(STDERR, "PRECONDITION NOT MET: cannot create a throwaway database -- {$e->getMessage()}\n");
    fwrite(STDERR, "On this machine root authenticates over the unix socket; set GAP460_MYSQL_SOCKET.\n");
    exit(2);
}

$exit = 0;

try {
    config(['database.default' => 'gap460']);
    DB::purge('gap460');

    echo "GAP-460 -- does the seeded platform operator hold `Edit User`?\n";
    echo "==============================================================\n";
    echo "Server:   " . DB::connection('gap460')->selectOne('SELECT VERSION() v')->v . "\n";
    echo "Database: {$database}\n\n";

    echo "Running migrations...\n";
    Artisan::call('migrate', ['--database' => 'gap460', '--force' => true]);
    echo "  done\n\n";

    // ---------------------------------------------------------------- 1. the suite's own fixture

    echo "1. THE SUITE'S FIXTURE -- what `makePlatformAdmin()` builds (control)\n";
    echo "---------------------------------------------------------------------\n";

    $fixture = new User();
    $fixture->name = 'Fixture Operator';
    $fixture->email = 'fixture-operator@example.test';
    $fixture->type = 'super admin';
    $fixture->password = bcrypt('x');
    $fixture->created_by = null;
    $fixture->is_active = 1;
    $fixture->email_verified_at = now();
    $fixture->save();

    $fixtureAsks = freshlyAsks($fixture->id, 'Edit User');
    $fixturePolicy = (new StorePolicy)->administerIdentity(User::find($fixture->id));

    echo "  type                              = '" . User::find($fixture->id)->type . "'\n";
    echo "  roles                             = " . (DB::table('role_user')->where('user_id', $fixture->id)->count() ?: 0) . "\n";
    echo "  isAbleTo('Edit User')             = " . ($fixtureAsks ? 'TRUE' : 'FALSE') . "\n";
    echo "  administerIdentity()              = " . ($fixturePolicy ? 'TRUE' : 'FALSE') . "\n\n";

    check(
        'A. the bare operator fixture is refused `Edit User` (so the red test is a true reading)',
        $fixtureAsks === false,
        'isAbleTo answered TRUE for a roleless operator, which would mean a super-admin bypass exists'
    );
    check(
        'A2. and the policy therefore refuses it',
        $fixturePolicy === false
    );

    // ---------------------------------------------------------------- 2. the real seeder chain

    echo "\n2. THE SEEDED DATABASE -- the real seeder chain, in DatabaseSeeder's order\n";
    echo "--------------------------------------------------------------------------\n";

    // The fixture row would make `User::where('type','super admin')->first()` non-empty and so
    // skip the seeder's whole super-admin block. Remove it: this section is about a FRESH seed.
    DB::table('users')->where('id', $fixture->id)->delete();
    Cache::flush();

    echo "  Running AddonSeeder, PlansTableSeeder, PermissionTableSeeder...\n";
    foreach (['AddonSeeder', 'PlansTableSeeder', 'PermissionTableSeeder'] as $seeder) {
        Artisan::call('db:seed', [
            '--class' => 'Database\\Seeders\\' . $seeder,
            '--database' => 'gap460',
            '--force' => true,
        ]);
        echo "    {$seeder} done\n";
    }
    echo "\n";

    Cache::flush();
    $seeded = User::where('type', 'super admin')->first();

    if (! $seeded) {
        fwrite(STDERR, "PRECONDITION NOT MET: the seeder created no `super admin` user.\n");
        exit(2);
    }

    $seededRoles = DB::table('role_user')
        ->join('roles', 'roles.id', '=', 'role_user.role_id')
        ->where('role_user.user_id', $seeded->id)
        ->pluck('roles.name')->all();

    $superAdminRoleRow = Role::where('name', 'super admin')->first();
    $superAdminGrantCount = $superAdminRoleRow
        ? DB::table('permission_role')->where('role_id', $superAdminRoleRow->id)->count()
        : 0;

    $seededAsks = freshlyAsks($seeded->id, 'Edit User');
    $seededPolicy = (new StorePolicy)->administerIdentity(User::find($seeded->id));

    echo "  users.id                          = {$seeded->id}\n";
    echo "  users.email                       = {$seeded->email}\n";
    echo "  users.type                        = '{$seeded->type}'\n";
    echo "  roles held                        = [" . implode(', ', $seededRoles) . "]\n";
    echo "  permissions on role `super admin` = {$superAdminGrantCount}\n";
    echo "  role holds `Edit User`            = " . (roleHolds('super admin', 'Edit User') ? 'YES' : 'NO') . "\n";
    echo "  isAbleTo('Edit User')             = " . ($seededAsks ? 'TRUE' : 'FALSE') . "\n";
    echo "  administerIdentity()              = " . ($seededPolicy ? 'TRUE' : 'FALSE') . "\n";
    echo "  permissions table rows            = " . Permission::count() . "\n\n";

    check(
        'B. the seeded operator is assigned the role named `super admin`',
        in_array('super admin', $seededRoles, true)
    );

    // THE FINDING, EITHER WAY. This check is written to record what the engine answers, not to
    // force a direction: both outcomes are reportable and the script says which it saw.
    if ($seededAsks) {
        check(
            'B2. the SEEDED operator DOES hold `Edit User` -- the lockout is fixture-only',
            true
        );
        check(
            'B3. and the policy admits the seeded operator',
            $seededPolicy === true,
            'isAbleTo answered TRUE but the policy still refused -- the second limb is the refuser'
        );
    } else {
        check(
            'B2. the SEEDED operator is REFUSED `Edit User` -- the lockout reaches production',
            false,
            'a seeded operator cannot administer a store; this is a real capability loss'
        );
    }

    // -------------------------------------------- 3. by which mechanism, and what the file itself says

    echo "3. WHICH MECHANISM GRANTED IT -- the seeder file has no givePermission() of its own\n";
    echo "-----------------------------------------------------------------------------------\n";

    $seederSource = file_get_contents(__DIR__ . '/../../../../database/seeders/PermissionTableSeeder.php');

    /* TOKENISED, NOT A REGEX. The first form of this line was `preg_replace('#//.*$|/*.*?*\/#ms', ...)`
       and the `s` modifier makes `.` match newlines, so `//.*$` consumed the file from its first
       `//` to the end -- every check below then passed or failed on an EMPTY string. Caught because
       two of them went red against a file I had already read. `token_get_all()` is the lexer's own
       answer and cannot be wrong about where a comment ends; this is the same hazard CLAUDE.md
       records as "a census that reads comments", in its other direction. */
    $sourceNoComments = '';
    foreach (token_get_all($seederSource) as $token) {
        if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
            continue;
        }
        $sourceNoComments .= is_array($token) ? $token[1] : $token;
    }

    foreach (['givePermission', 'attachPermission', 'syncPermissions', 'attachPermissions'] as $spelling) {
        check(
            "C. PermissionTableSeeder.php contains no `{$spelling}(`",
            ! str_contains($sourceNoComments, $spelling . '(')
        );
    }
    check(
        'C2. but it DOES call `Utility::addNewData()`, which is the grant mechanism',
        str_contains($sourceNoComments, 'Utility::addNewData()')
    );
    /* THE DEAD LOCAL, COUNTED AS WRITES AND READS RATHER THAN AS OCCURRENCES. The variable appears
       TWICE -- `Role::create()` inside the `if (! $role)` arm and `Role::where(...)->first()` after
       it -- and BOTH are assignments, so the claim under test is "no read", not "one occurrence".
       My first form asserted `=== 1` and went red against a file whose two writes I had already
       read: counting the wrong thing is how a census answers a question nobody asked. */
    $superAdminRoleWrites = preg_match_all('/\$superAdminRole\s*=(?!=)/', $sourceNoComments);
    $superAdminRoleMentions = substr_count($sourceNoComments, '$superAdminRole');

    check(
        'C3. every `$superAdminRole` mention in the seeder is a WRITE -- the local is never read, so'
        . ' the role it names is never given a permission by this file',
        $superAdminRoleMentions === $superAdminRoleWrites && $superAdminRoleWrites > 0,
        "{$superAdminRoleMentions} mentions, {$superAdminRoleWrites} of them assignments"
    );

    echo "\n";

    // -------------------------------------------- 4. the one state in which the operator IS refused

    echo "4. THE STATE IN WHICH THE SEEDED OPERATOR *IS* REFUSED\n";
    echo "-------------------------------------------------------\n";
    echo "  `Utility::addNewData()` grants to `Role::where('name','LIKE','super admin')->first()`\n";
    echo "  under a null guard, so where that ROLE ROW is absent the grant is a silent no-op.\n";
    echo "  Simulating: strip the role's grants and re-run addNewData() with the role DELETED.\n\n";

    $roleId = $superAdminRoleRow->id;
    DB::table('permission_role')->where('role_id', $roleId)->delete();
    DB::table('role_user')->where('role_id', $roleId)->delete();
    DB::table('roles')->where('id', $roleId)->delete();
    Cache::flush();

    Utility::addNewData();
    Cache::flush();

    $rolelessAsks = freshlyAsks($seeded->id, 'Edit User');
    $rolelessPolicy = (new StorePolicy)->administerIdentity(User::find($seeded->id));

    echo "  role `super admin` exists         = " . (Role::where('name', 'super admin')->exists() ? 'YES' : 'NO') . "\n";
    echo "  isAbleTo('Edit User')             = " . ($rolelessAsks ? 'TRUE' : 'FALSE') . "\n";
    echo "  administerIdentity()              = " . ($rolelessPolicy ? 'TRUE' : 'FALSE') . "\n\n";

    check(
        'F. with the `super admin` ROLE ROW absent the operator is refused, and addNewData() cannot repair it',
        $rolelessAsks === false && $rolelessPolicy === false,
        'the null guard in addNewData() means no role row => no grant => the door is shut'
    );

    // -------------------------------------------- 5. addNewData() is idempotent and needs no session

    echo "5. addNewData() WITH NOBODY SIGNED IN -- restore the role and re-run\n";
    echo "---------------------------------------------------------------------\n";

    $restored = Role::create(['name' => 'super admin', 'created_by' => 0]);
    User::find($seeded->id)->addRole($restored);
    Cache::flush();

    $beforeRepair = freshlyAsks($seeded->id, 'Edit User');

    check(
        'D. a freshly recreated `super admin` role carries nothing, so the operator is refused',
        $beforeRepair === false
    );

    check(
        'D2. nobody is signed in (addNewData()\'s `$usr` is assigned and never read)',
        auth()->user() === null
    );

    Utility::addNewData();
    Cache::flush();

    $afterRepair = freshlyAsks($seeded->id, 'Edit User');
    $afterPolicy = (new StorePolicy)->administerIdentity(User::find($seeded->id));

    echo "  after one addNewData():\n";
    echo "    role holds `Edit User`          = " . (roleHolds('super admin', 'Edit User') ? 'YES' : 'NO') . "\n";
    echo "    isAbleTo('Edit User')           = " . ($afterRepair ? 'TRUE' : 'FALSE') . "\n";
    echo "    administerIdentity()            = " . ($afterPolicy ? 'TRUE' : 'FALSE') . "\n\n";

    check(
        'D3. addNewData() restores the grant with no session, so a login repairs the door',
        $afterRepair === true && $afterPolicy === true
    );

    /* ------------------------------- 6. THE BREADTH FINDING: FOUR DEAD OPERATOR BYPASSES */

    echo "\n6. THE SHAPE FOUR DOORS AWAY -- where the same limb order IS a lockout\n";
    echo "----------------------------------------------------------------------\n";
    echo "  `StorePolicy::administerIdentity()` asks `Edit User` before operator status and is NOT\n";
    echo "  a lockout, because `addNewData()` grants that name. FOUR other abilities have the same\n";
    echo "  shape with a name it does NOT grant, so their own `isPlatformAdmin()` limb is DEAD CODE:\n";
    echo "  the permission question above it refuses the operator and returns before it is reached.\n\n";

    /* Drive the real policies with the real seeded operator. Asked DIRECTLY and not over HTTP: a
       policy refusal and a handler's own not-found branch are both a 302 at the route, which
       CLAUDE.md records as the same status and opposite facts. */
    $op = User::find($seeded->id);

    $orderNotePolicy = new \App\Policies\OrderNotePolicy();
    $rolePolicy = new \App\Policies\RolePolicy();

    /* A store, an order and a role for the operator to act on, so a refusal cannot be "no subject". */
    $store = Store::first();
    $orderId = DB::table('orders')->insertGetId([
        'product_order_id' => 'GAP460-' . uniqid(),
        'customer_id' => 0,
        'store_id' => $store->id,
        'created_by' => $seeded->id,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $order = \App\Models\Order::withoutGlobalScopes()->find($orderId);

    $role = Role::create(['name' => 'gap460-subject', 'created_by' => $seeded->id]);
    $role->store_id = $store->id;
    $role->save();

    if (! $order || ! $role) {
        fwrite(STDERR, "PRECONDITION NOT MET: could not build an order and a role subject.\n");
        exit(2);
    }

    check(
        'G0. premise: the subjects exist, so a refusal below is the gate and not a missing row',
        $order !== null && $role !== null
    );

    $deadBypasses = [
        'OrderNotePolicy::create' => ['Create Order Note', fn () => $orderNotePolicy->create($op, $order)],
        'OrderNotePolicy::delete' => ['Delete Order Note', fn () => $orderNotePolicy->delete(
            $op,
            /* forceFill, not the fillable constructor: if `store_id` were not fillable the subject
               would carry a null store and the policy's own `empty($note->store_id)` arm could
               produce the refusal instead of the limb under test. */
            (new \App\Models\OrderNote)->forceFill([
                'order_id' => $order->id,
                'store_id' => $store->id,
                'note' => 'GAP-460 subject',
            ])
        )],
        'RolePolicy::update' => ['Edit Role', fn () => $rolePolicy->update($op, $role)],
        'RolePolicy::delete' => ['Delete Role', fn () => $rolePolicy->delete($op, $role)],
    ];

    foreach ($deadBypasses as $ability => [$permission, $call]) {
        Cache::flush();
        $holds = freshlyAsks($seeded->id, $permission);
        $answer = $call();

        echo "  {$ability}\n";
        echo "      requires                      = '{$permission}'\n";
        echo "      role `super admin` holds it   = " . ($holds ? 'YES' : 'NO') . "\n";
        echo "      policy admits the operator    = " . ($answer ? 'TRUE' : 'FALSE') . "\n";

        check(
            "G. {$ability}: its `isPlatformAdmin()` limb is DEAD -- the seeded operator is refused",
            $holds === false && $answer === false,
            $holds
                ? "the operator DOES hold '{$permission}', so this entry is wrong and J121 must be re-measured"
                : 'the operator holds neither the permission nor the bypass'
        );
    }

    echo "\n  THE CONTROL, which is what makes the four readings above mean something.\n";
    echo "  `RolePolicy::create()` is operator-FIRST in the SAME FILE, so the same operator, the\n";
    echo "  same role row and the same `isPlatformAdmin()` helper give the opposite answer:\n\n";

    Cache::flush();
    $createHolds = freshlyAsks($seeded->id, 'Create Role');
    $createAnswer = $rolePolicy->create(User::find($seeded->id));

    echo "  RolePolicy::create\n";
    echo "      requires                      = 'Create Role'\n";
    echo "      role `super admin` holds it   = " . ($createHolds ? 'YES' : 'NO') . "\n";
    echo "      policy admits the operator    = " . ($createAnswer ? 'TRUE' : 'FALSE') . "\n\n";

    check(
        'G5. CONTROL: `RolePolicy::create()` admits the operator WITHOUT the permission, because its'
        . ' operator limb is first -- so the four refusals above are the limb ORDER and nothing else',
        $createHolds === false && $createAnswer === true,
        'the control did not separate the two orders, so the four readings above prove less than claimed'
    );

    echo "\n";
    echo "==============================================================\n";
    echo "checks: {$checks}   failures: {$failures}\n";

    $exit = $failures > 0 ? 1 : 0;
} catch (\Throwable $e) {
    fwrite(STDERR, "\nUNCAUGHT: " . get_class($e) . ' -- ' . $e->getMessage() . "\n");
    fwrite(STDERR, $e->getTraceAsString() . "\n");
    $exit = 1;
} finally {
    try {
        config(['database.default' => 'gap460_bootstrap']);
        DB::purge('gap460');
        DB::connection('gap460_bootstrap')->statement("DROP DATABASE IF EXISTS `{$database}`");
        echo "\nThrowaway database {$database} dropped.\n";
    } catch (\Throwable $e) {
        fwrite(STDERR, "WARNING: could not drop {$database} -- {$e->getMessage()}\n");
    }
}

exit($exit);
