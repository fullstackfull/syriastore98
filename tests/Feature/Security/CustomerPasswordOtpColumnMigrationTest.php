<?php

namespace Tests\Feature\Security;

use App\Models\Customer;
use App\Models\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Security\SecurityTestCase;

/**
 * P01-SEC-13: `customers.password_otp` is an INTEGER column that the web password-reset flow
 * writes a 60-character bcrypt hash into.
 *
 * WHAT THESE TESTS CAN AND CANNOT ESTABLISH, stated first because it decides how much the green
 * ticks below are worth.
 *
 * CAN: that the column is declared integer and that no migration alters it; that the prepared
 * migration widens it and reverses; that the web flow's verify step now bounds wrong answers;
 * that both of its POST routes are throttled.
 *
 * CANNOT: the MySQL failure itself. This container has the PDO mysql client driver and no MySQL
 * server (measured). SQLite's type affinity stores the hash unchanged, which is exactly why the
 * existing suite never caught this. The engine behaviour is therefore argued from the declared
 * type plus documented MySQL semantics -- error 1366 under STRICT_TRANS_TABLES, coercion to 0
 * without it -- and the first precondition in the draft's docblock is to confirm it on the real
 * server. No test here should be read as evidence about MySQL.
 */
class CustomerPasswordOtpColumnMigrationTest extends SecurityTestCase
{
    use \Tests\Support\StripsSourceComments;

    use RefreshDatabase;

    private function draftPath(): string
    {
        return base_path('database/migrations/_sec13_pending/0001_draft_widen_customers_password_otp.php.draft');
    }

    // ===================================================================================
    // THE DEFECT, AS THE REPOSITORY STATES IT
    // ===================================================================================

    public function test_the_column_is_declared_integer_and_nothing_alters_it(): void
    {
        $create = file_get_contents(
            base_path('database/migrations/2023_12_15_112855_create_customers_table.php')
        );

        $this->assertStringContainsString("integer('password_otp')", $create,
            'The create migration no longer declares password_otp as an integer; this finding '
            . 'and its prepared migration need re-deriving.');

        $altering = [];

        foreach (glob(base_path('database/migrations/*.php')) ?: [] as $file) {
            if (basename($file) === '2023_12_15_112855_create_customers_table.php') {
                continue;
            }

            if (str_contains((string) file_get_contents($file), 'password_otp')) {
                $altering[] = basename($file);
            }
        }

        $this->assertSame([], $altering,
            'A migration now touches password_otp: ' . implode(', ', $altering));
    }

    /**
     * INVERTED ON 2026-12-06, NOT DELETED -- `P1-MIG-02`.
     *
     * This test used to assert that the web flow DOES write `Hash::make((string) $otp)` into
     * `password_otp`, i.e. that the defect was still live, and its own failure message said the
     * right response to it going red was that "the type mismatch may be resolved differently than
     * this package assumes". It was: the credential now lives in
     * `CustomerPasswordResetService`'s cache record and the column is written NULL, so the flow
     * works on MySQL with no migration at all. Inverting rather than deleting keeps the pin: if
     * anybody puts a hash back into that column the defect returns in full, and nothing else in
     * the suite would notice, because SQLite accepts it.
     *
     * KEYED ON THE SOURCE WITH COMMENTS STRIPPED, because the explanation of why the line was
     * removed NAMES the line -- the census-reads-its-own-prose trap `CLAUDE.md` records being hit
     * eight times. Measured: without stripping, this assertion fails against correct code.
     */
    public function test_the_web_flow_no_longer_writes_a_bcrypt_hash_into_that_column(): void
    {
        $source = $this->sourceWithoutComments(
            'app/Http/Controllers/Customer/Auth/CustomerLoginController.php'
        );

        $this->assertStringNotContainsString('$customer->password_otp = Hash::make', $source,
            'A bcrypt hash is being written into customers.password_otp again. That column is '
            . 'INTEGER and no migration alters it, so on MySQL the value is stored as 0 (or '
            . 'raises in strict mode) and Hash::check can never match -- the secure web reset is '
            . 'broken for every customer, 100% of the time, and SQLite is the only reason the '
            . 'suite would not say so. The credential belongs in '
            . 'CustomerPasswordResetService (P1-MIG-02).');

        $this->assertStringContainsString('$customer->password_otp = null;', $source,
            'The send handler no longer writes NULL over password_otp. A stale value from before '
            . 'P1-MIG-02 must not be left readable as a live credential.');

        $this->assertStringContainsString('verifyOtp(', $source,
            'The verify handler no longer checks the code through CustomerPasswordResetService, '
            . 'so either the credential has moved again or the check has been removed.');

        // The width the prepared migration was derived from, kept because the draft still names
        // it: 60 characters for bcrypt against a column that holds at most 11 digits.
        $this->assertSame(60, strlen(Hash::make('123456')),
            'The hashing driver no longer produces 60-character output; the prepared column width '
            . 'should be re-checked against it.');
    }

    // ===================================================================================
    // THE PREPARED MIGRATION IS NOT RUNNABLE
    // ===================================================================================

    public function test_the_prepared_migration_cannot_be_discovered_or_run(): void
    {
        $this->assertFileExists($this->draftPath());

        // Property 1: Laravel's own non-recursive glob cannot reach it.
        $discovered = glob(base_path('database/migrations/*_*.php')) ?: [];

        foreach ($discovered as $file) {
            $this->assertStringNotContainsString('_sec13_pending', $file,
                'The P01-SEC-13 draft is discoverable by the migration glob. It must not be '
                . 'applicable by a deploy that runs `php artisan migrate`.');
        }

        // Property 2: nothing in the directory ends in .php, so it stays unrunnable even if the
        // directory were ever registered as a migration path.
        $this->assertSame([], array_map('basename', glob(dirname($this->draftPath()) . '/*.php') ?: []),
            'A file in the P01-SEC-13 staging directory is named *.php rather than *.php.draft.');

        $this->assertFileExists(dirname($this->draftPath()) . '/README.md');
    }

    public function test_nothing_registers_the_staging_directory_as_a_migration_path(): void
    {
        foreach (glob(base_path('app/Providers/*.php')) ?: [] as $provider) {
            $this->assertStringNotContainsString('_sec13_pending', (string) file_get_contents($provider));
        }

        $this->assertNotContains(
            realpath(dirname($this->draftPath())),
            array_map('realpath', app('migrator')->paths()),
            'The staging directory is a registered migration path.'
        );
    }

    // ===================================================================================
    // AND IT WORKS -- EXECUTED, NOT ASSERTED FROM ITS SOURCE
    // ===================================================================================

    /**
     * The draft is loaded and run against the real test schema, then reversed. This is the only
     * evidence that it is a working migration rather than a plausible-looking file.
     */
    public function test_the_prepared_migration_widens_the_column_and_preserves_every_row(): void
    {
        [$merchant, $store] = $this->makeTenant();

        $customer = Customer::forceCreate([
            'first_name' => 'Shopper', 'last_name' => 'sec13',
            'email' => 'sec13-' . uniqid() . '@example.test',
            'password' => bcrypt('original-password-not-real'),
            'store_id' => $store->id, 'status' => 1, 'register_type' => 'email',
        ]);

        // A pre-existing numeric value, of the kind a server would already be holding.
        DB::table('customers')->where('id', $customer->id)->update(['password_otp' => 4321]);

        $customersBefore = DB::table('customers')->count();
        $emailBefore = DB::table('customers')->where('id', $customer->id)->value('email');
        $passwordBefore = DB::table('customers')->where('id', $customer->id)->value('password');

        $migration = require $this->draftPath();
        $migration->up();

        // Every row and every other column is untouched.
        $this->assertSame($customersBefore, DB::table('customers')->count(),
            'The migration changed the number of customer rows.');
        $this->assertSame($emailBefore, DB::table('customers')->where('id', $customer->id)->value('email'));
        $this->assertSame($passwordBefore, DB::table('customers')->where('id', $customer->id)->value('password'));
        $this->assertSame('4321', (string) DB::table('customers')->where('id', $customer->id)->value('password_otp'),
            'The pre-existing value did not survive the widening.');

        // And the column now holds what the web flow writes to it.
        $hash = Hash::make('123456');
        DB::table('customers')->where('id', $customer->id)->update(['password_otp' => $hash]);

        $stored = (string) DB::table('customers')->where('id', $customer->id)->value('password_otp');

        $this->assertSame(60, strlen($stored),
            'The widened column truncated the hash.');
        $this->assertTrue(Hash::check('123456', $stored),
            'The stored value is no longer a usable hash, so the web verify step would still fail.');
    }

    /**
     * INVERTED 2026-12-05, NOT DELETED, which is this repository's convention for a pin that
     * encoded a behaviour the project then decided was wrong. The case that stood here read:
     *
     *     public function test_the_prepared_migration_reverses_and_says_what_that_costs()
     *         ...
     *         // The hash cannot survive the narrowing, and is cleared rather than coerced to a 0
     *         // the verify step would read as "a code exists".
     *         $this->assertNull(DB::table('customers')->where('id', $customer->id)->value('password_otp'),
     *             'The rollback left a coerced value in the column instead of clearing it.');
     *
     * Every word of that was TRUE of the draft it measured, and it is the measurement that makes
     * the case against it: `down()` reached into `customers` and wrote NULL over a live reset
     * credential, then narrowed the column, **because the column existed**. That is the exact
     * shape `CLAUDE.md` §1 records as GATE F's founding defect -- *"two drafts dropped a column
     * BECAUSE it existed and a rollback destroyed 45 `cost_price` values"* -- and the sibling
     * `_j74_pending` draft's own `down()` cites that same sentence as the reason it is a no-op.
     * The two prepared migrations in this repository therefore disagreed about the rule, and this
     * one was the one on the wrong side of it.
     *
     * THE DECISIVE SCENARIO IS THE DRAFT'S OWN FIRST PRECONDITION, not a hypothetical:
     * *"a server provisioned outside these migrations may already be VARCHAR, in which case this
     * is a no-op and should simply be dropped."* On such a server `up()` changes nothing, so the
     * widening is not this migration's to reverse -- and the old `down()` would still have NULLed
     * every stored hash and narrowed a column it never touched. `migrate:rollback` is one command
     * away from that, and no backup names it as the thing that was lost.
     *
     * So the reversal is now a documented no-op and these cases assert that, in the two directions
     * the old one could not tell apart.
     */
    public function test_the_prepared_rollback_rewrites_no_customer_row(): void
    {
        [$merchant, $store] = $this->makeTenant();

        $customer = Customer::forceCreate([
            'first_name' => 'Shopper', 'last_name' => 'sec13b',
            'email' => 'sec13b-' . uniqid() . '@example.test',
            'password' => bcrypt('original-password-not-real'),
            'store_id' => $store->id, 'status' => 1, 'register_type' => 'email',
        ]);

        $migration = require $this->draftPath();
        $migration->up();

        // An in-flight reset at the moment of rollback: the merchant's shopper has a live code.
        $hash = Hash::make('123456');
        DB::table('customers')->where('id', $customer->id)->update([
            'password_otp' => $hash,
            'password_otp_datetime' => now(),
        ]);

        $rows = DB::table('customers')->count();

        $migration->down();

        $this->assertSame($rows, DB::table('customers')->count(),
            'The rollback changed the number of customer rows.');

        $this->assertSame($hash, (string) DB::table('customers')->where('id', $customer->id)->value('password_otp'),
            'The rollback REWROTE a customer row. A `down()` that destroys the credential it '
            . 'finds is the 45-`cost_price` shape: it damages data because the data was there. '
            . 'Reverse this column by hand, on purpose, with a backup -- or not at all.');

        $this->assertNotNull(DB::table('customers')->where('id', $customer->id)->value('email'),
            'The rollback damaged the customer row.');
    }

    /**
     * THE PRECONDITION-1 SERVER: the column is already wide before this migration is ever run, so
     * `up()` is a no-op and there is nothing for `down()` to reverse. A `down()` keyed on the
     * column's EXISTENCE cannot tell this server from one it widened itself.
     */
    public function test_the_prepared_rollback_does_not_narrow_a_column_it_did_not_widen(): void
    {
        [$merchant, $store] = $this->makeTenant();

        // Provisioned outside these migrations, which the draft's own precondition 1 names.
        Schema::table('customers', function ($table) {
            $table->string('password_otp', 255)->nullable()->change();
        });

        $customer = Customer::forceCreate([
            'first_name' => 'Shopper', 'last_name' => 'sec13d',
            'email' => 'sec13d-' . uniqid() . '@example.test',
            'password' => bcrypt('original-password-not-real'),
            'store_id' => $store->id, 'status' => 1, 'register_type' => 'email',
        ]);

        $hash = Hash::make('123456');
        DB::table('customers')->where('id', $customer->id)->update(['password_otp' => $hash]);

        $migration = require $this->draftPath();
        $migration->up();
        $migration->down();

        /*
         * THE SAFE SET IS ENUMERATED, NOT THE DANGEROUS ONE, and the spellings are why: this
         * assertion first read `assertSame('string', ...)` and the driver answered `varchar`,
         * because `getColumnType()` reports the raw declared type here rather than Laravel's
         * abstract name -- the same call reads `integer` when the rollback has narrowed it. Keying
         * on one spelling of "wide" would have failed against a correct fix; keying on one spelling
         * of "narrow" would pass against the next engine's. So the two spellings a string column
         * answers with are both named, and anything else -- `integer` included -- fails.
         */
        $this->assertContains(
            DB::getSchemaBuilder()->getColumnType('customers', 'password_otp'),
            ['string', 'varchar'],
            'The rollback NARROWED a column this migration never widened.'
        );

        $this->assertSame($hash, (string) DB::table('customers')->where('id', $customer->id)->value('password_otp'),
            'The rollback destroyed a hash on a server whose column this migration did not change.');
    }

    /**
     * `up()` GUARDS ON THE COLUMN'S SHAPE, NOT ON ITS NAME.
     *
     * `GateFSchemaGuard`'s opening paragraph is the argument: a `hasColumn()` guard answers only
     * *"is there something by this name"*, so it is proof that a `CREATE` would fail and NOT proof
     * that proceeding -- or skipping -- is safe. The draft's `up()` guarded on exactly that.
     * {@see \App\Support\Database\CustomerPasswordOtpSchema::assertAlterIsSafe()} refuses a shape
     * this migration was not written for, naming it, and changes nothing.
     */
    public function test_the_prepared_migration_refuses_a_column_shape_it_was_not_written_for(): void
    {
        Schema::table('customers', function ($table) {
            $table->date('password_otp')->nullable()->change();
        });

        $migration = require $this->draftPath();

        try {
            $migration->up();
            $this->fail('The migration altered a column whose live shape it was never measured '
                . 'against. It must refuse and change nothing.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('password_otp', $e->getMessage());
            $this->assertStringContainsString('date', strtolower($e->getMessage()),
                'The refusal does not name the shape it disagreed with, so it is not actionable.');
        }

        $this->assertSame('date', DB::getSchemaBuilder()->getColumnType('customers', 'password_otp'),
            'The refusal altered the column anyway.');
    }

    public function test_the_prepared_migration_is_a_no_op_where_the_column_is_already_absent(): void
    {
        Schema::table('customers', function ($table) {
            $table->dropColumn('password_otp');
        });

        $migration = require $this->draftPath();

        // Guarded, so a server provisioned outside these migrations cannot be broken by it.
        $migration->up();
        $migration->down();

        $this->assertFalse(Schema::hasColumn('customers', 'password_otp'));
    }

    // ===================================================================================
    // THE CONTROLS THE MIGRATION DEPENDS ON
    //
    // Applying the widening alone turns a flow that cannot verify at all into one that can be
    // guessed. These are the reason the two belong in one release.
    // ===================================================================================

    public function test_the_web_verify_step_bounds_wrong_answers(): void
    {
        $source = file_get_contents(
            base_path('app/Http/Controllers/Customer/Auth/CustomerLoginController.php')
        );

        $this->assertStringContainsString('MAX_OTP_ATTEMPTS', $source,
            'The web verify step has no attempt limit. The prepared migration must not be '
            . 'applied until it does -- it would make a dead flow brute-forceable.');

        $this->assertSame(
            \App\Services\CustomerPasswordResetService::MAX_ATTEMPTS,
            \App\Http\Controllers\Customer\Auth\CustomerLoginController::MAX_OTP_ATTEMPTS,
            'The two surfaces of one feature disagree about how many wrong answers are allowed.'
        );
    }

    public function test_both_web_otp_routes_are_throttled(): void
    {
        $routes = app('router')->getRoutes();

        foreach (['customer.password.otp.send', 'customer.password.otp.verify'] as $name) {
            $route = $routes->getByName($name);

            $this->assertNotNull($route, "Route {$name} is gone.");

            $this->assertContains('throttle:auth', $route->gatherMiddleware(),
                "Route {$name} carries no rate limiter, so codes can be minted or guessed as fast "
                . 'as the server will answer.');
        }
    }

    /**
     * THE LIMIT IS EXERCISED, not just present in the source. Driven through the real route so
     * the session binding, the expiry check and the counter are all in play.
     *
     * This runs on SQLite, where the INTEGER column accepts the hash -- which is the only reason
     * the flow can be driven at all here. On MySQL today it would refuse at the `empty()` check
     * before ever reaching the counter.
     */
    public function test_the_attempt_limit_destroys_the_code_after_five_wrong_answers(): void
    {
        [$merchant, $store] = $this->makeTenant();

        Setting::forceCreate([
            'name' => 'MAIL_DRIVER', 'value' => 'log',
            'store_id' => $store->id, 'created_by' => $merchant->id,
        ]);

        $customer = Customer::forceCreate([
            'first_name' => 'Shopper', 'last_name' => 'sec13c',
            'email' => 'sec13c-' . uniqid() . '@example.test',
            'password' => bcrypt('original-password-not-real'),
            'store_id' => $store->id, 'status' => 1, 'register_type' => 'email',
        ]);

        // The state the send step leaves behind, written directly so this test does not depend on
        // the store's SMS/SMTP integration being configured.
        $customer->password_otp = Hash::make('123456');
        $customer->password_otp_datetime = now();
        $customer->save();

        $this->withSession([
            'password_otp_customer_id' => $customer->id,
            'password_otp_store_id' => $store->id,
            'password_otp_store_slug' => $store->slug,
        ]);

        for ($i = 0; $i < \App\Http\Controllers\Customer\Auth\CustomerLoginController::MAX_OTP_ATTEMPTS; $i++) {
            $this->post('/' . $store->slug . '/forgot-password/otp/verify', ['otp' => '000000']);
        }

        // The budget is spent, so even the CORRECT code must now be refused...
        $this->post('/' . $store->slug . '/forgot-password/otp/verify', ['otp' => '123456']);

        // ...and the code itself is destroyed rather than left for further guessing.
        $this->assertNull($customer->fresh()->password_otp,
            'The code survived the attempt limit, so guessing can continue against it.');

        $this->assertFalse((bool) session('password_otp_verified'),
            'The flow granted verification after the attempt limit was exhausted.');
    }
}
