<?php

/**
 * GAP-527 — THE WHATSAPP TOGGLE'S `notification_id` GUARD, MEASURED ON A REAL ENGINE.
 * =================================================================================================
 *
 * WHAT THE ROW SAID, AND WHY IT COULD NOT BE SETTLED IN THE SUITE.
 *
 * `GAP-526` gave `SettingController::whatsapp_notification()` a guard: a `notification_id` that is
 * not a plain positive integer is refused before the handler queries. `GAP-527` was raised in the
 * same breath to say that the guard is *unprovable here* -- the suite runs on SQLite `:memory:`
 * (`phpunit.xml`), where `where('id', '5abc')` matches nothing, so the guard defends against a
 * coercion the test engine does not perform. It was recorded as a SURVIVING MUTANT: with the guard
 * deleted, all 14 cases of `tests/Feature/Merchant/WhatsappNotificationToggleTest` stay green.
 *
 * The row's residual was therefore the missing INSTRUMENT, not a missing fix -- and it closed with
 * *"NO MYSQL IS AVAILABLE IN THIS CONTAINER, so nothing is claimed against one."* **That premise is
 * what this script refutes by running.** `CLAUDE.md` §3 records that the same sentence has been
 * wrong in both directions, that it is a claim about a CONTAINER rather than about the project, and
 * that four harnesses sat on the roster asserting nothing because they insisted on a TCP account
 * nothing creates while the runner was handing them a socket all along. This one takes the socket
 * (or TCP), states its own preconditions, and creates and drops its own throwaway database.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT IT ESTABLISHES, BY EXECUTION, IN BOTH DIRECTIONS
 * -------------------------------------------------------------------------------------------------
 *
 *   [3] THE PREMISE: that this engine really does coerce. Raw SQL, then the query builder, then the
 *       model, then the handler's own three-clause predicate -- in the order a reader doubts them.
 *       Measured against the real `whatsapp_messages` table built by the repository's own
 *       migration, not hand-written DDL.
 *
 *   [4] THE BROKEN SHAPE, KEPT AS A PERMANENT CONTROL. The pre-`GAP-526` handler body, verbatim
 *       apart from the guard, is run against the same server and TOGGLES A ROW THE CALLER DID NOT
 *       NAME. This is the arm that makes the negative mean something: `verify-coupon-redemption-cap`
 *       keeps both of its broken shapes for exactly this reason -- if the engine's behaviour ever
 *       changes, the control goes red and SAYS SO, instead of the whole script quietly passing
 *       because there was nothing left to defend against.
 *
 *   [5] THE SHIPPED GUARD, DRIVEN. The real `SettingController::whatsapp_notification()` with the
 *       real principal, against the same row, with the same input: refused, and the row untouched
 *       in the TABLE.
 *
 *   [6] THE POSITIVE CONTROL, WITHOUT WHICH [5] IS VACUOUS. The refusal message for a coerced id and
 *       for a genuinely missing row is the SAME STRING by design (`GAP-526`: a miss is a refusal,
 *       not a crash), so "the body said error" distinguishes nothing on its own. The clean id must
 *       toggle the row through the same handler in the same process, or [5] would also pass for a
 *       handler that refuses everything.
 *
 *   [7] REACHABILITY: the same refusal over the real route, through the real middleware stack
 *       (`web, auth, xss, setlocate, verified`), on MySQL -- so nobody can say the guard sits behind
 *       a door that never opens.
 *
 *   [8] FAITHFULNESS: that the control arm in [4] is still a replica of the shipped query, and that
 *       the shipped handler still holds the guard. A control that has drifted from the code it is a
 *       control FOR is the decay this script exists to prevent. Read with comments stripped --
 *       `CLAUDE.md` §3's census-reads-comments trap is live in this very file, whose prose contains
 *       both `ctype_digit` and the broken predicate.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT IT CATCHES, MEASURED BY REVERTING THE FIX -- INCLUDING THE ONE IT DOES NOT
 * -------------------------------------------------------------------------------------------------
 *
 * This project's test-driven rule is stricter than the vendored skill's: after the fix, revert it
 * and confirm the instrument fails again, because the failure mode here is a test that passes for
 * the wrong reason. All three limbs of the guard were deleted in turn, against this same server:
 *
 *   - the WHOLE guard removed          -> 7 of 43 checks fail, each naming the spelling that got in.
 *                                         The same deletion leaves all 14 cases of
 *                                         `WhatsappNotificationToggleTest` GREEN on SQLite, which is
 *                                         the surviving mutant GAP-527 was raised to record.
 *   - `strlen($notificationId) > 18`   -> 2 of 43 fail. IT SURVIVED THE FIRST VERSION OF THIS SCRIPT
 *                                         (41 checks, 0 failures), for the reason written out at the
 *                                         PHP_INT_MAX row in [2]; the row was seeded to make it
 *                                         observable, and that is the only reason this line can be
 *                                         written.
 *   - `(int) $notificationId`          -> 1 of 43 fails, and ONLY in section [8], which reads the
 *                                         source. STATED PLAINLY BECAUSE THE OPPOSITE WOULD BE A
 *                                         FALSE CLAIM: that cast is defence in depth and is NOT
 *                                         behaviourally observable once `ctype_digit()` has passed,
 *                                         since `'5'` and `5` select the same row on any engine. It
 *                                         is worth keeping (it is what makes the comparison
 *                                         engine-independent for the value just accepted) and it is
 *                                         not something this harness proves by execution.
 *
 * AND ONE READING THAT WAS NOT EXPECTED, REPORTED WHETHER OR NOT IT FLATTERS THE GUARD: section [3]
 * enumerates nine string spellings, and the engine's coercion is WIDER than the one the row names.
 * `'5abc'` is the headline, but a leading space, a trailing space, a `+` sign, scientific notation
 * and a trailing dot all coerce to the same row as well, and `ctype_digit()` refuses every one of
 * them. `'05'` is the boundary in the other direction: it IS admitted, and should be, because it
 * names row 5 unambiguously in any engine. Both edges are asserted, because a guard whose limits
 * nobody measured is the next row.
 *
 * -------------------------------------------------------------------------------------------------
 * HOW TO RUN
 * -------------------------------------------------------------------------------------------------
 *
 *   GAP527_MYSQL_SOCKET=/run/mysqld/mysqld.sock \
 *   GAP527_MYSQL_DATABASE=gap527_verify \
 *   GAP527_MYSQL_USERNAME=root GAP527_MYSQL_PASSWORD= \
 *   php tests/Support/Security/bin/verify-notification-id-coercion-on-mysql.php
 *
 * or with GAP527_MYSQL_HOST / GAP527_MYSQL_PORT instead of a socket. An EXPLICITLY EMPTY socket
 * selects TCP, which is what the `mysql-verifications` CI job needs and what
 * `MysqlVerificationRosterIsCompleteTest` asserts of every harness in this directory.
 *
 * NEVER POINT IT AT THE DEVELOPMENT OR PRODUCTION SERVER. It issues CREATE DATABASE and DROP
 * DATABASE, and refuses a database name containing neither 'gap527' nor 'verify'.
 *
 * Exit code 0 means every assertion held.
 */

require __DIR__ . '/../../../../vendor/autoload.php';

$app = require_once __DIR__ . '/../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\Store;
use App\Models\User;
use App\Models\WhatsappMessage;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

$checks = 0;
$failures = [];

function ok(string $what): void
{
    global $checks;
    $checks++;
    echo "  ok    {$what}\n";
}

function bad(string $what, string $detail = ''): void
{
    global $checks, $failures;
    $checks++;
    $failures[] = $what . ($detail !== '' ? " -- {$detail}" : '');
    echo "  FAIL  {$what}" . ($detail !== '' ? "\n        {$detail}" : '') . "\n";
}

function check(bool $condition, string $what, string $detail = ''): void
{
    $condition ? ok($what) : bad($what, $detail);
}

function is_same($expected, $actual, string $what): void
{
    check($expected === $actual, $what,
        'expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
}

// ---------------------------------------------------------------------------------------
// [1] PRECONDITIONS
// ---------------------------------------------------------------------------------------

/* `?: ''`, NOT `?: '<a path>.sock'`. An UNSET socket and an EXPLICITLY EMPTY one must mean
   different things: empty selects TCP, which is the only mode a CI service container offers.
   `MysqlVerificationRosterIsCompleteTest::test_no_harness_turns_an_explicitly_empty_socket_variable_into_a_path`
   fails on the other spelling, and it was written after twelve harnesses had it. */
$socket = getenv('GAP527_MYSQL_SOCKET') ?: '';
$host = getenv('GAP527_MYSQL_HOST') ?: '127.0.0.1';
$port = (int) (getenv('GAP527_MYSQL_PORT') ?: 3306);
$database = getenv('GAP527_MYSQL_DATABASE') ?: 'gap527_verify';
$username = getenv('GAP527_MYSQL_USERNAME') ?: 'root';
$password = getenv('GAP527_MYSQL_PASSWORD');
$password = $password === false ? '' : $password;

if (! str_contains($database, 'gap527') && ! str_contains($database, 'verify')) {
    fwrite(STDERR, "REFUSING: the database name '{$database}' contains neither 'gap527' nor 'verify'.\n"
        . "This script issues DROP DATABASE. Name the throwaway database accordingly.\n");
    exit(2);
}

$baseConn = [
    'driver' => 'mysql',
    'charset' => 'utf8mb4',
    'collation' => 'utf8mb4_unicode_ci',
    'prefix' => '',
    'prefix_indexes' => true,
    /* STRICT, which is NOT production's setting (`config/database.php` ships `strict => false`) and
       is deliberate: it is the HARDER case for the finding. If the coercion holds under strict mode
       it holds under production's looser one, and section [3] asserts the mode it measured under
       rather than assuming it. */
    'strict' => true,
    'engine' => null,
    'username' => $username,
    'password' => $password,
];
if ($socket !== '') {
    $baseConn['unix_socket'] = $socket;
} else {
    $baseConn['host'] = $host;
    $baseConn['port'] = $port;
}

config(['database.connections.gap527_server' => $baseConn + ['database' => '']]);

echo "GAP-527 -- `notification_id` COERCION AND THE SHIPPED GUARD, ON A REAL MySQL SERVER\n";
echo str_repeat('=', 90) . "\n";

try {
    $version = DB::connection('gap527_server')->selectOne('SELECT VERSION() AS v')->v;
} catch (\Throwable $e) {
    fwrite(STDERR, "\nPRECONDITION NOT MET: could not reach MySQL -- " . $e->getMessage() . "\n"
        . "Set GAP527_MYSQL_SOCKET (or GAP527_MYSQL_HOST/GAP527_MYSQL_PORT) to a throwaway server.\n"
        . "MariaDB's root here authenticates by unix socket, so a TCP connection as root answers\n"
        . "\"Access denied for user 'root'@'localhost'\" and reads like a permissions failure.\n");
    exit(3);
}

DB::connection('gap527_server')->statement("DROP DATABASE IF EXISTS `{$database}`");
DB::connection('gap527_server')->statement("CREATE DATABASE `{$database}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

config(['database.default' => 'mysql']);
config(['database.connections.mysql' => $baseConn + ['database' => $database]]);
DB::purge('mysql');

/* `WhatsappMessage` is `Cachable` (CLAUDE.md §1: most models are), and the configured cache store
   is `database`, which would resolve a `cache` table on the DEFAULT connection. `array` keeps the
   model cache in process, exactly as the suite does -- and it also makes the flushes in [4]/[5]
   load-bearing rather than cosmetic, because under `array` a stale read persists for the whole
   run. Session likewise: `Auth` must not try to write a `sessions` table. */
config(['cache.default' => 'array', 'session.driver' => 'array']);
$app->forgetInstance('session');
$app->forgetInstance('session.store');
$app->forgetInstance(\Illuminate\Session\SessionManager::class);

/* A THROWAWAY ENCRYPTION KEY, GENERATED HERE, FOR SECTION [7] ONLY -- and the diagnosis is worth
   recording because the symptom names nothing useful. A worktree has no `.env`, so `app.key` is
   empty; the `web` middleware group opens with `EncryptCookies`, which resolves the encrypter, which
   throws `MissingAppKeyException` -- and the routed request answers HTTP 500 `{"message":"Server
   Error"}` for a GOOD id and a BAD one alike. That is indistinguishable in the output from the
   handler crashing, which is the very thing GAP-526 fixed, so it would read as a regression in the
   subject. It was caught here only because the POSITIVE CONTROL failed too.
   Random, never committed, and irrelevant to what is measured: nothing in this script reads or
   writes an encrypted value. `app.debug` is on so that an unexpected 500 names itself rather than
   printing "Server Error" -- the same choice `verify-d32-stripe-writer-on-mysql` makes, and it has
   no bearing here because every response read below is JSON. */
config(['app.key' => 'base64:' . base64_encode(random_bytes(32)), 'app.debug' => true]);
$app->forgetInstance('encrypter');
$app->forgetInstance(\Illuminate\Encryption\Encrypter::class);
$app->forgetInstance(\Illuminate\Contracts\Encryption\Encrypter::class);

$sqlMode = DB::connection('mysql')->selectOne('SELECT @@SESSION.sql_mode AS m')->m;

echo "server      : {$version}\n";
echo "connection  : " . ($socket !== '' ? "socket {$socket}" : "tcp {$host}:{$port}") . "\n";
echo "database    : {$database}  (created by this script, dropped at the end)\n";
echo "sql_mode    : {$sqlMode}\n";
echo str_repeat('-', 90) . "\n";

$exitCode = 0;

try {
    // ---------------------------------------------------------------------------------------
    // [2] THE SUBJECT: the real schema, the real models, one merchant, one store, two rows
    // ---------------------------------------------------------------------------------------

    echo "\n[2] Build the subject from the repository's own migrations\n";

    $migrateExit = Artisan::call('migrate', ['--force' => true]);
    if ($migrateExit !== 0) {
        fwrite(STDERR, "migrate failed (exit {$migrateExit}):\n" . Artisan::output() . "\n");
        throw new RuntimeException('could not build the schema');
    }

    $idColumn = DB::connection('mysql')->selectOne(
        "SELECT COLUMN_TYPE FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = ? AND TABLE_NAME = 'whatsapp_messages' AND COLUMN_NAME = 'id'",
        [$database]
    );
    check($idColumn !== null && str_contains(strtolower($idColumn->COLUMN_TYPE), 'int'),
        '`whatsapp_messages`.`id` is an INTEGER column, built by the repository\'s own migration',
        $idColumn ? "observed: {$idColumn->COLUMN_TYPE}" : 'column missing');

    /* A merchant who is their own tenant root -- type `admin`, so `creatorId()` is their own id and
       the handler's `$usr->type == 'admin'` limb admits them. `created_by = 1` is NOT a tenant
       (CLAUDE.md §1); it is simply what every merchant row carries here. */
    $merchant = User::forceCreate([
        'name' => 'GAP527 Merchant',
        'email' => 'gap527-merchant-' . uniqid() . '@example.test',
        'password' => bcrypt('not-a-real-password'),
        'type' => 'admin',
        'created_by' => 1,
        'default_language' => 'en',
        'email_verified_at' => now(),
    ]);
    $store = Store::create([
        'name' => 'GAP527 Store',
        'email' => 'gap527-store-' . uniqid() . '@example.test',
        'slug' => 'gap527-store-' . uniqid(),
        'theme_id' => 'stylique',
        'created_by' => $merchant->id,
        'is_active' => 1,
        'default_language' => 'en',
    ]);
    $merchant->current_store = $store->id;
    $merchant->save();

    /* TWO rows, so that "the engine picked a row" can be told apart from "the engine picked THE row
       the caller did not name". The decoy carries the opposite flag, so a toggle of the wrong one is
       visible rather than coincidentally identical. */
    $targetId = (int) DB::connection('mysql')->table('whatsapp_messages')->insertGetId([
        'name' => 'New Order', 'from' => '+10000000001', 'user_id' => $merchant->id,
        'is_active' => 1, 'store_id' => $store->id, 'created_by' => $merchant->id,
        'created_at' => now(), 'updated_at' => now(),
    ]);
    $decoyId = (int) DB::connection('mysql')->table('whatsapp_messages')->insertGetId([
        'name' => 'Order Shipped', 'from' => '+10000000002', 'user_id' => $merchant->id,
        'is_active' => 0, 'store_id' => $store->id, 'created_by' => $merchant->id,
        'created_at' => now(), 'updated_at' => now(),
    ]);

    check($targetId > 0 && $decoyId !== $targetId,
        "two notification rows exist in the merchant's store (target #{$targetId}, decoy #{$decoyId})");

    /* A THIRD ROW, AT PHP_INT_MAX, AND IT EXISTS BECAUSE A CHECK OF MINE PASSED FOR THE WRONG
       REASON. The guard has two limbs -- `ctype_digit()` and `strlen() > 18` -- and the first
       version of section [5] asserted the length limb by sending 20 digits and reading an `error`
       body. It passed, and it passed WITH THE LIMB DELETED: `ctype_digit('99...9')` is true, PHP's
       `(int)` saturates at PHP_INT_MAX, and no row has that id, so the handler's own not-found
       branch answers with THE SAME MESSAGE. CLAUDE.md §1 states the rule that was broken --
       *"key a refusal assertion on the REASON ... a refusal from a missing row and a refusal from a
       gate are the same status and opposite facts"* -- and the mutant survived 41 checks to prove
       it. Giving the saturated value a row of its own makes the limb's absence observable: without
       it, a caller who types twenty 9s toggles THIS row, which is a row they did not name. Inserted
       last, because it sets AUTO_INCREMENT past anything a later insert could use. */
    $saturatedId = PHP_INT_MAX;
    DB::connection('mysql')->table('whatsapp_messages')->insert([
        'id' => $saturatedId, 'name' => 'Saturation Decoy', 'from' => '+10000000003',
        'user_id' => $merchant->id, 'is_active' => 1, 'store_id' => $store->id,
        'created_by' => $merchant->id, 'created_at' => now(), 'updated_at' => now(),
    ]);
    (new WhatsappMessage)->flushCache();
    check((int) DB::connection('mysql')->table('whatsapp_messages')->where('id', $saturatedId)->value('is_active') === 1,
        'a third row exists at id = PHP_INT_MAX (' . $saturatedId . '), enabled -- the target of the '
        . 'length limb, see the comment above');

    /* EVERY readback in this script goes through the RAW TABLE, never through the model. CLAUDE.md
       §1: a `Cachable` model answers from the cache, and under `CACHE_STORE=array` a stale read
       lives for the rest of the process -- which is three measured false readings in this repo. The
       question here is what is IN THE TABLE after a handler ran, so the table is what is read. */
    $storedFlag = fn (int $id) => DB::connection('mysql')->table('whatsapp_messages')
        ->where('id', $id)->value('is_active');

    /* And the reverse of the same hazard: a raw WRITE leaves the model cache serving the pre-write
       row, so every restore between arms is followed by an explicit flush. */
    $restore = function (int $id, int $flag): void {
        DB::connection('mysql')->table('whatsapp_messages')->where('id', $id)->update(['is_active' => $flag]);
        (new WhatsappMessage)->flushCache();
    };

    is_same(1, (int) $storedFlag($targetId), 'premise: the target row starts enabled');
    is_same(0, (int) $storedFlag($decoyId), 'premise: the decoy row starts disabled');

    Auth::guard('web')->setUser($merchant);
    is_same($merchant->id, auth()->user()?->id, 'the merchant is the authenticated principal');
    is_same($store->id, (int) getCurrentStore(), 'getCurrentStore() resolves the merchant\'s store');

    // ---------------------------------------------------------------------------------------
    // [3] THE PREMISE: this engine coerces a non-numeric string to an integer in a comparison
    // ---------------------------------------------------------------------------------------

    echo "\n[3] The premise -- the coercion the guard defends against, on THIS engine\n";

    $probe = $targetId . 'abc';

    /* (a) Raw SQL. The narrowest possible statement of the claim, with a bound parameter, which is
           how the application sends it -- so nobody can answer "that is string interpolation". */
    $raw = DB::connection('mysql')->select(
        'SELECT id FROM whatsapp_messages WHERE id = ?', [$probe]
    );
    check(count($raw) === 1 && (int) $raw[0]->id === $targetId,
        "[a] raw SQL: `WHERE id = '{$probe}'` returns row #{$targetId} -- THE COERCION IS REAL HERE",
        'returned ' . json_encode(array_map(fn ($r) => $r->id, $raw)));

    /* MySQL reports it rather than hiding it, which is worth recording: the information is on the
       connection and no application reads it. Under STRICT_TRANS_TABLES this is still a WARNING and
       not an error, because strict mode governs data-change statements, not comparisons. */
    $warnings = DB::connection('mysql')->select('SHOW WARNINGS');
    $warningText = implode(' | ', array_map(fn ($w) => $w->Code . ' ' . $w->Message, $warnings));
    check($warningText !== '' && str_contains($warningText, '1292'),
        '[a] the server raises warning 1292 "Truncated incorrect ... value" and carries on -- so the '
        . 'coercion is silent to the application even under STRICT_TRANS_TABLES',
        'SHOW WARNINGS said: ' . ($warningText ?: '(nothing)'));

    /* (b) Through the query builder, which is what the handler is built from. */
    $builderRow = DB::connection('mysql')->table('whatsapp_messages')->where('id', $probe)->first();
    check($builderRow !== null && (int) $builderRow->id === $targetId,
        "[b] the query builder: `->where('id', '{$probe}')->first()` answers row #{$targetId}");

    /* (c) Through the real model -- `WhatsappMessage` is absent from `scoped_models`
           (`config/tenancy.php`), so no global scope narrows this and `user_id`/`store_id` in the
           handler are the only narrowing there is. */
    $modelRow = WhatsappMessage::on('mysql')->where('id', $probe)->first();
    check($modelRow !== null && (int) $modelRow->id === $targetId,
        "[c] the real model: `WhatsappMessage::where('id', '{$probe}')->first()` answers row #{$targetId}");

    /* (d) And the engine's coercion is WIDER than the single spelling the row names. Each of these
           is a string no caller should be able to turn into a row id, and each one does. */
    $spellings = [
        'a non-numeric suffix' => $targetId . 'abc',
        'a leading space' => ' ' . $targetId,
        'a trailing space' => $targetId . ' ',
        'an explicit plus sign' => '+' . $targetId,
        'scientific notation' => $targetId . 'e0',
        'a trailing decimal point' => $targetId . '.',
        'a trailing newline' => $targetId . "\n",
        'SQL-looking trailing text' => $targetId . ' OR 1=1',
    ];
    $coercing = [];
    foreach ($spellings as $label => $value) {
        $hit = DB::connection('mysql')->table('whatsapp_messages')->where('id', $value)->first();
        if ($hit !== null && (int) $hit->id === $targetId) {
            $coercing[$label] = $value;
        }
    }
    check(count($coercing) === count($spellings),
        '[d] all ' . count($spellings) . ' coercing spellings reach row #' . $targetId
        . ' -- the family is wider than the one value the row names',
        'these did NOT coerce: ' . json_encode(array_diff_key($spellings, $coercing)));

    /* THE OTHER DIRECTION OF THE SAME MEASUREMENT: a leading-zero id is NOT an attack. It names the
       row unambiguously in any engine, and the guard admits it. Asserted so that a later
       "tighten the guard" change cannot quietly start refusing a legitimate caller. */
    $zeroPadded = '0' . $targetId;
    $padded = DB::connection('mysql')->table('whatsapp_messages')->where('id', $zeroPadded)->first();
    check($padded !== null && (int) $padded->id === $targetId,
        "[d] control: '{$zeroPadded}' also reaches row #{$targetId}, and it is a legitimate spelling "
        . 'of that id rather than a coercion -- `ctype_digit` admits it, by design');

    /* AND THE CONTRAST THAT MAKES THE WHOLE ROW EXIST: the same comparison on the engine the suite
       actually runs on. Not asserted from memory -- executed, in-process, on a scratch SQLite
       database built here. This is the half that explains why 14 green Feature cases proved
       nothing. */
    config(['database.connections.gap527_sqlite' => [
        'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false,
    ]]);
    DB::connection('gap527_sqlite')->statement(
        'CREATE TABLE whatsapp_messages (id INTEGER PRIMARY KEY AUTOINCREMENT, is_active INTEGER)'
    );
    DB::connection('gap527_sqlite')->table('whatsapp_messages')->insert(['id' => $targetId, 'is_active' => 1]);
    $sqliteHit = DB::connection('gap527_sqlite')->table('whatsapp_messages')->where('id', $probe)->first();
    check($sqliteHit === null,
        "[e] the CONTRAST: on SQLite the identical comparison `where('id', '{$probe}')` matches "
        . 'NOTHING -- which is why the guard is a surviving mutant in the Feature suite and why this '
        . 'script exists');

    // ---------------------------------------------------------------------------------------
    // [4] THE BROKEN SHAPE, KEPT AS A PERMANENT CONTROL
    // ---------------------------------------------------------------------------------------

    echo "\n[4] CONTROL -- the pre-GAP-526 handler body, which acts on a row the caller did not name\n";

    /* This is the shipped handler's own query with the guard taken out, and NOTHING ELSE changed:
       the same three predicates, the same model, the same `is_active` normalisation, the same
       authenticated principal and the same store resolution. Section [8] asserts it is still a
       faithful replica of the live code.
       It is kept forever, for the reason `verify-coupon-redemption-cap-on-mysql` keeps both of its
       broken shapes: if this server, this driver or a later MySQL ever stops coercing, THIS arm goes
       red and names the change, instead of the script passing because the hazard quietly left. */
    $unguardedHandler = function (string $notificationId, $status) use ($merchant) {
        $currentStore = getCurrentStore();

        $row = WhatsappMessage::on('mysql')
            ->where('user_id', $merchant->id)
            ->where('store_id', $currentStore)
            ->where('id', $notificationId)
            ->first();

        if ($row === null) {
            return 'no row';
        }

        $row->is_active = $status == 1 ? 1 : 0;
        $row->save();

        return 'toggled #' . $row->id;
    };

    $restore($targetId, 1);
    $controlVerdict = $unguardedHandler($probe, 0);

    is_same('toggled #' . $targetId, $controlVerdict,
        "CONTROL: the unguarded body matched row #{$targetId} for `notification_id={$probe}`");
    is_same(0, (int) $storedFlag($targetId),
        "CONTROL: and it WROTE to that row -- a caller who named nothing valid disabled notification "
        . "#{$targetId}. This is the defect GAP-526's guard exists to stop, measured rather than argued");
    is_same(0, (int) $storedFlag($decoyId),
        'CONTROL: the decoy row is untouched, so the write above was a row SELECTION and not a '
        . 'table-wide update');

    // ---------------------------------------------------------------------------------------
    // [5] THE SHIPPED GUARD, DRIVEN -- the real controller method, the real principal
    // ---------------------------------------------------------------------------------------

    echo "\n[5] The SHIPPED handler refuses every one of those spellings, and writes nothing\n";

    $controller = $app->make(App\Http\Controllers\SettingController::class);

    $drive = function ($notificationId, $status) use ($controller) {
        $request = Illuminate\Http\Request::create(
            '/update-whatsapp-notification', 'GET',
            ['notification_id' => $notificationId, 'status' => $status]
        );
        $request->setLaravelSession(app('session.store'));
        app()->instance('request', $request);

        $response = $controller->whatsapp_notification($request);

        return json_decode((string) $response->getContent(), true) ?: [];
    };

    $refused = [];
    $wrote = [];
    foreach ($spellings as $label => $value) {
        $restore($targetId, 1);
        $body = $drive($value, 0);

        if (! array_key_exists('error', $body)) {
            $refused[$label] = 'body was ' . json_encode($body);
        }
        if ((int) $storedFlag($targetId) !== 1) {
            $wrote[$label] = $value;
        }
    }

    check($refused === [],
        'the shipped handler REFUSES all ' . count($spellings) . ' coercing spellings (an `error` body, '
        . 'not a `success` one)',
        json_encode($refused));
    check($wrote === [],
        'and row #' . $targetId . ' is still enabled in the TABLE after every one of them -- the guard '
        . 'runs BEFORE the query, so the coercion in [3] is never reached',
        'these wrote anyway: ' . json_encode($wrote));

    /* THE OVERFLOW EDGE, keyed on the ROW and not on the message. 20 digits is a valid
       `ctype_digit` string whose `(int)` cast saturates at PHP_INT_MAX -- so the second limb is the
       only thing between the caller and the row seeded at that id in [2]. Eighteen digits is the
       widest value that CANNOT saturate (999999999999999999 < PHP_INT_MAX), which is why the limb
       reads 18. */
    $restore($targetId, 1);
    $restore($saturatedId, 1);
    $overflow = $drive(str_repeat('9', 20), 0);
    check(array_key_exists('error', $overflow),
        'a 20-digit id is refused',
        'body was ' . json_encode($overflow));
    is_same(1, (int) $storedFlag($saturatedId),
        'and THE ROW AT PHP_INT_MAX IS UNTOUCHED -- which is the assertion that distinguishes the '
        . 'length limb from the handler\'s own not-found branch, both of which answer with the same '
        . 'message. Without this seeded row the same check passed with the limb deleted');
    is_same(1, (int) $storedFlag($targetId), 'and the target row is untouched too');

    /* An id belonging to nobody, for completeness: the same refusal, which is the point of [6]. */
    $restore($targetId, 1);
    $missing = $drive((string) ($targetId + 100000), 0);
    check(array_key_exists('error', $missing),
        'a well-formed id with no row is refused with the SAME message -- which is why [6] exists',
        'body was ' . json_encode($missing));

    // ---------------------------------------------------------------------------------------
    // [6] THE POSITIVE CONTROL -- without which [5] passes for a handler that refuses everything
    // ---------------------------------------------------------------------------------------

    echo "\n[6] POSITIVE CONTROL -- the clean id still works, in this process, on this server\n";

    $restore($targetId, 1);
    $good = $drive((string) $targetId, 0);
    check(array_key_exists('success', $good),
        'the legitimate id is ADMITTED by the same handler in the same process',
        'body was ' . json_encode($good));
    is_same(0, (int) $storedFlag($targetId),
        'and the row really changed in the table -- so [5]\'s "nothing happened" is a refusal and not '
        . 'a broken harness');

    $restore($targetId, 0);
    $back = $drive((string) $targetId, 1);
    check(array_key_exists('success', $back), 'and back on again');
    is_same(1, (int) $storedFlag($targetId), 'the flag returned to 1');

    /* The leading-zero boundary from [3], driven: admitted, because it names the row. */
    $restore($targetId, 1);
    $paddedBody = $drive($zeroPadded, 0);
    check(array_key_exists('success', $paddedBody),
        "'{$zeroPadded}' is admitted -- the guard refuses coercion, not zero padding",
        'body was ' . json_encode($paddedBody));
    is_same(0, (int) $storedFlag($targetId), "and '{$zeroPadded}' toggled the row it names");

    // ---------------------------------------------------------------------------------------
    // [7] REACHABILITY -- the same refusal over the real route and the real middleware stack
    // ---------------------------------------------------------------------------------------

    echo "\n[7] REACHABILITY -- over the real route, through `web, auth, xss, setlocate, verified`\n";

    $route = collect(app('router')->getRoutes()->getRoutes())
        ->first(fn ($r) => $r->uri() === 'update-whatsapp-notification');
    check($route !== null && in_array('GET', $route->methods(), true),
        'the handler is routed as GET update-whatsapp-notification',
        $route ? implode(',', $route->methods()) : 'no such route');
    check($route !== null && in_array('auth', $route->gatherMiddleware(), true),
        'and the route really carries the `auth` middleware, so this is the merchant-facing door',
        $route ? implode(', ', $route->gatherMiddleware()) : '');

    $httpDrive = function (array $query) use ($app, $merchant) {
        /* `setUser()` rather than `login()`: the guard is memoised on the AuthManager singleton, so
           the principal survives the kernel pass without a session write. */
        Auth::guard('web')->setUser($merchant);
        $kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
        $request = Illuminate\Http\Request::create(
            '/update-whatsapp-notification', 'GET', $query, [], [], ['HTTP_ACCEPT' => 'application/json']
        );

        $response = $kernel->handle($request);

        if ($response->getStatusCode() >= 500) {
            fwrite(STDERR, "  [5xx body] " . substr((string) $response->getContent(), 0, 500) . "\n");
        }

        return $response;
    };

    $restore($targetId, 1);
    $httpBad = $httpDrive(['notification_id' => $probe, 'status' => 0]);
    $httpBadBody = json_decode((string) $httpBad->getContent(), true) ?: [];
    is_same(200, $httpBad->getStatusCode(),
        'over HTTP the refusal is a 200 with an `error` body, not a 500 -- GAP-526\'s "a miss is a '
        . 'refusal, not a crash", since the page\'s own $.ajax has no error callback');
    check(array_key_exists('error', $httpBadBody),
        "over the real route, `notification_id={$probe}` is refused",
        'body was ' . substr((string) $httpBad->getContent(), 0, 300));
    is_same(1, (int) $storedFlag($targetId), 'and the row is untouched after the routed request');

    $restore($targetId, 1);
    $httpGood = $httpDrive(['notification_id' => (string) $targetId, 'status' => 0]);
    $httpGoodBody = json_decode((string) $httpGood->getContent(), true) ?: [];
    check(array_key_exists('success', $httpGoodBody),
        'REACHABILITY CONTROL: the clean id succeeds over the same route, so the refusal above is the '
        . 'guard and not a closed door',
        'body was ' . substr((string) $httpGood->getContent(), 0, 300));
    is_same(0, (int) $storedFlag($targetId), 'and the routed request really wrote to the table');

    // ---------------------------------------------------------------------------------------
    // [8] FAITHFULNESS -- the control in [4] is still a replica, and the guard is still shipped
    // ---------------------------------------------------------------------------------------

    echo "\n[8] The control is still a replica of the live code\n";

    /* COMMENTS STRIPPED, and the trap is live in THIS file: the prose above contains both
       `ctype_digit` and the broken predicate, so a naive grep over either file would be satisfied by
       writing about the thing rather than by the thing. CLAUDE.md §3 records eight instances. */
    $strip = function (string $relative): string {
        $out = '';
        foreach (token_get_all(file_get_contents(__DIR__ . '/../../../../' . $relative)) as $token) {
            if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            $out .= is_array($token) ? $token[1] : $token;
        }

        return $out;
    };

    $controllerSource = $strip('app/Http/Controllers/SettingController.php');
    $handlerStart = strpos($controllerSource, 'function whatsapp_notification(');
    $handlerBody = $handlerStart === false
        ? ''
        : substr($controllerSource, $handlerStart, strpos($controllerSource, 'function whatsapp_notification_setting(') - $handlerStart);

    check($handlerBody !== '', 'the shipped handler was located in the controller source');
    check(str_contains($handlerBody, 'ctype_digit'),
        'the shipped handler still holds the `ctype_digit` guard this script measured -- if it is '
        . 'ever removed, [5] above becomes a measurement of nothing');
    foreach (["where('user_id'", "where('store_id'", "where('id'"] as $clause) {
        check(str_contains($handlerBody, $clause),
            "the control in [4] still mirrors the shipped predicate: {$clause}");
    }
    check(str_contains($handlerBody, "(int) \$notificationId"),
        'the shipped handler passes the validated value as an `(int)`, so the comparison is not '
        . 'engine-dependent even for the value it just accepted');

    echo "\n";
} catch (\Throwable $e) {
    bad('the script ran to completion', get_class($e) . ': ' . $e->getMessage()
        . ' @ ' . $e->getFile() . ':' . $e->getLine());
    $exitCode = 1;
} finally {
    echo "[9] Tear down\n";
    try {
        DB::purge('mysql');
        DB::connection('gap527_server')->statement("DROP DATABASE IF EXISTS `{$database}`");
        ok("dropped the throwaway database `{$database}`");
    } catch (\Throwable $e) {
        bad("dropped the throwaway database `{$database}`", $e->getMessage());
    }
}

echo "\n" . str_repeat('=', 90) . "\n";
echo "checks: {$checks}   failures: " . count($failures) . "\n";

if ($failures !== []) {
    echo "\nFAILED:\n";
    foreach ($failures as $f) {
        echo "  - {$f}\n";
    }
    exit(1);
}

echo "\nALL ASSERTIONS HELD on {$version}.\n";
exit($exitCode);
