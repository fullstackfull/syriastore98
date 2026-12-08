<?php

namespace Tests\Feature\Security;

use PDO;
use Tests\Support\ScansPhpMethods;
use Tests\Support\StripsSourceComments;
use Tests\TestCase;

/**
 * `P01-LEDGER-PLT-02` -- THE COUNTING HALF: THE REPORTING SCRIPT IS NOW PROVEN, NOT MERELY PRESENT.
 * =================================================================================================
 *
 * THE ROW'S FOUR CRITERIA, AND WHICH ONE THIS CLOSES. `P1-PLT-02` (#34) carries two acceptance
 * criteria and two tests, and the 2026-10-22 read-only audit returned BLOCKED with *"2 of 4 PROVEN,
 * 1 UNPROVEN, 1 OWNER-GATED"*. The UNPROVEN one is the second test: *"A reporting script counts
 * existing NULL-store rows without changing them."* `tests/Support/Security/bin/report-null-store-orders.php`
 * was written for it and **nothing anywhere ran it or asserted anything about it** -- it was
 * recorded in the row as *"prepared, not run against production"*, and a reader could reasonably
 * take the whole counting half as blocked on an operator. It is not: *being a correct read-only
 * counter* is a property of the script, measurable here, and only *the production figure* needs an
 * operator. This class measures the script. The production run stays with the owner and is still
 * named in the row.
 *
 * WHY A SUBPROCESS AND NOT A FUNCTION CALL. The script is a script: it boots the framework itself,
 * reads `config('database.default')`, prints to stdout and chooses an exit code. All four of those
 * are part of what the criterion asks for -- an operator will run exactly this, once, against a
 * live database, and what they get is the stdout and the exit status. `require`-ing it inside the
 * suite would boot a second kernel inside the running one and would measure none of that. So each
 * case runs `php <script>` with `DB_CONNECTION`/`DB_DATABASE` pointing at a throwaway SQLite FILE.
 * That override works because Laravel's dotenv repository is immutable: a variable already in the
 * environment wins over `.env`, so the child reads the database this test built and never the
 * developer's own. Asserted below rather than assumed -- `test_the_child_process_really_reads_the_database_this_test_built`
 * is the premise case, because if the override silently failed every other assertion here would be
 * measuring the suite's own empty `:memory:` database and reading green.
 *
 * WHY A HAND-BUILT `orders` TABLE. The real `orders` migration declares scores of columns and this
 * script touches seven. A full migration run per case would cost seconds and would couple this
 * test to every later schema change for no gain, so the throwaway database carries exactly the
 * columns the script reads. **The cost is stated:** this proves the script's logic and its
 * read-only behaviour, not that it survives the production table's constraints -- and it cannot,
 * because the script only ever issues SELECTs, which is itself the thing being proven.
 *
 * THE NO-MODIFICATION ASSERTION IS A WHOLE-DATABASE COMPARISON, not a row count. A count is
 * satisfied by an UPDATE that rewrites every `store_id`, which is precisely the mistake the row
 * forbids (*"COUNTED and reported (not modified)"*, and the script's own closing line says
 * deciding what to do with these rows is the owner's). So the fixture hashes every column of every
 * row, plus the schema, before and after.
 *
 * AND THE SOURCE CENSUS ENUMERATES THE SAFE SET, which is CLAUDE.md §3's rule: a list of dangerous
 * spellings (`update(`, `delete(`, `truncate(`) is always short by the one nobody thought of --
 * `upsert`, `increment`, `DB::unprepared`, a raw `PDO::exec`. So every database call the script
 * makes is collected and required to be in an allowlist of READ-ONLY builder methods. A method
 * nobody anticipated fails by default, which is the direction that cannot be wrong twice.
 */
class NullStoreOrderReportScriptTest extends TestCase
{
    use ScansPhpMethods;
    use StripsSourceComments;

    private const SCRIPT = 'tests/Support/Security/bin/report-null-store-orders.php';

    /**
     * Every database-facing call the script is allowed to make.
     *
     * Read-only by construction: terminals that return values, the predicate and projection
     * builders that shape them, and the two framework reads the script opens with. `DB::raw` is
     * here because the script uses it for `count(*) as n` inside a `select()`; it is a projection,
     * not a statement, and the census asserts separately that no raw STATEMENT verb appears.
     */
    private const READ_ONLY_CALLS = [
        'table', 'select', 'selectRaw', 'raw', 'where', 'whereNull', 'orWhere', 'whereNotNull',
        'groupBy', 'orderBy', 'orderByDesc', 'count', 'get', 'first', 'value', 'min', 'max', 'sum',
        'exists', 'pluck', 'hasTable', 'hasColumn',
    ];

    /** @var list<string> */
    private array $databases = [];

    protected function tearDown(): void
    {
        foreach ($this->databases as $path) {
            @unlink($path);
        }

        $this->databases = [];

        parent::tearDown();
    }

    /** A throwaway SQLite file carrying only the columns the script reads. */
    private function database(bool $withOrdersTable = true): string
    {
        $path = tempnam(sys_get_temp_dir(), 'plt02-') . '.sqlite';
        $this->databases[] = $path;

        $pdo = new PDO('sqlite:' . $path);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        if ($withOrdersTable) {
            $pdo->exec('CREATE TABLE orders (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                store_id INTEGER NULL,
                customer_id INTEGER NULL,
                payment_type TEXT NULL,
                payment_status TEXT NULL,
                product_json TEXT NULL,
                created_at TEXT NULL
            )');
        } else {
            // A database that exists and is readable but holds no `orders` -- the operator who
            // points the script at the wrong connection.
            $pdo->exec('CREATE TABLE something_else (id INTEGER PRIMARY KEY)');
        }

        return $path;
    }

    private function seedRows(string $path, array $rows): void
    {
        $pdo = new PDO('sqlite:' . $path);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        $insert = $pdo->prepare('INSERT INTO orders (store_id, customer_id, payment_type, payment_status, product_json, created_at)
            VALUES (:store_id, :customer_id, :payment_type, :payment_status, :product_json, :created_at)');

        foreach ($rows as $row) {
            $insert->execute($row + [
                'store_id' => null,
                'customer_id' => null,
                'payment_type' => null,
                'payment_status' => null,
                'product_json' => null,
                'created_at' => '2026-01-01 00:00:00',
            ]);
        }
    }

    /** The three rows every counting case uses: one real order, one NULL-store, one zero-store. */
    private function seedTheRowShapesTheRowDescribes(string $path): void
    {
        $this->seedRows($path, [
            // A real storefront order of a real store: must NOT be counted.
            ['store_id' => 7, 'customer_id' => 3, 'payment_type' => 'cod', 'payment_status' => 'pending', 'product_json' => '[{"id":1}]', 'created_at' => '2026-01-01 00:00:00'],
            // The blank plan purchase the five handlers used to write: NULL store, no customer, no lines.
            ['store_id' => null, 'customer_id' => null, 'payment_type' => 'Mercado', 'payment_status' => 'succeeded', 'product_json' => null, 'created_at' => '2026-02-02 00:00:00'],
            // The same defect with a zero rather than a NULL, which `getCurrentStore()` also fails to resolve.
            ['store_id' => 0, 'customer_id' => 0, 'payment_type' => 'Skrill', 'payment_status' => 'succeeded', 'product_json' => '[]', 'created_at' => '2026-03-03 00:00:00'],
        ]);
    }

    /** @return array{0: string, 1: string, 2: int} stdout, stderr, exit code */
    private function runScript(string $database): array
    {
        $errors = tempnam(sys_get_temp_dir(), 'plt02-err-');
        $this->databases[] = $errors;

        $command = 'DB_CONNECTION=' . escapeshellarg('sqlite')
            . ' DB_DATABASE=' . escapeshellarg($database)
            . ' php ' . escapeshellarg(base_path(self::SCRIPT))
            . ' 2>' . escapeshellarg($errors);

        exec($command, $output, $status);

        return [implode("\n", $output), (string) file_get_contents($errors), $status];
    }

    /** Everything in the database, so that ANY write shows up and not only a change in row count. */
    private function fingerprint(string $path): string
    {
        $pdo = new PDO('sqlite:' . $path);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        $state = [];

        foreach ($pdo->query("SELECT name, sql FROM sqlite_master ORDER BY name")->fetchAll(PDO::FETCH_ASSOC) as $object) {
            $state[] = $object;
        }

        foreach ($pdo->query('SELECT * FROM orders ORDER BY id')->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $state[] = $row;
        }

        return hash('sha256', serialize($state));
    }

    public function test_the_script_the_row_names_is_where_the_row_says_it_is(): void
    {
        $this->assertFileExists(base_path(self::SCRIPT),
            'The row cites this path as its evidence. If the script moved, the row is citing nothing.');
    }

    public function test_the_child_process_really_reads_the_database_this_test_built(): void
    {
        /*
         * THE PREMISE CASE. If the environment override did not reach the child -- a future
         * Laravel making its dotenv repository mutable would do it -- the child would read the
         * suite's own configuration, find an empty or absent `orders`, and every counting
         * assertion below would read green against a database this test never touched. So: seed a
         * number that cannot occur by accident and require the child to print it.
         */
        $database = $this->database();
        $this->seedRows($database, array_fill(0, 13, ['store_id' => null, 'payment_type' => 'Mercado', 'payment_status' => 'succeeded']));

        [$stdout, $stderr, $status] = $this->runScript($database);

        $this->assertSame(0, $status, "The script failed:\n{$stderr}");
        $this->assertStringContainsString('connection: sqlite', $stdout, 'The child did not read the connection this test set.');
        $this->assertStringContainsString('13 of 13', $stdout,
            "The child did not read the database this test built, so nothing below this case is measuring the script.\n{$stdout}");
    }

    public function test_it_counts_the_null_store_and_the_zero_store_rows_and_leaves_the_real_order_out(): void
    {
        $database = $this->database();
        $this->seedTheRowShapesTheRowDescribes($database);

        [$stdout, $stderr, $status] = $this->runScript($database);

        $this->assertSame(0, $status, "The script failed:\n{$stderr}");
        $this->assertStringContainsString('orders with no store (store_id NULL or 0): 2 of 3', $stdout,
            "The count is wrong. A store-7 order must not be counted and a store_id of 0 must be.\n{$stdout}");
    }

    public function test_it_reports_the_blank_plan_purchase_fingerprint_and_the_date_range(): void
    {
        $database = $this->database();
        $this->seedTheRowShapesTheRowDescribes($database);

        [$stdout, , ] = $this->runScript($database);

        // The row's purpose is for the owner to recognise WHAT the orphans are, not just how many.
        $this->assertStringContainsString('of which no customer and no lines (the blank-plan-purchase shape): 2', $stdout, $stdout);
        $this->assertStringContainsString('created_at range: 2026-02-02 00:00:00 .. 2026-03-03 00:00:00', $stdout, $stdout);
        $this->assertStringContainsString('Mercado', $stdout, 'The breakdown by payment_type is missing.');
        $this->assertStringContainsString('Skrill', $stdout, 'The breakdown by payment_type is missing.');
        $this->assertStringNotContainsString('cod', $stdout, "The real store's order appeared in the breakdown.");
    }

    public function test_it_changes_nothing_at_all(): void
    {
        $database = $this->database();
        $this->seedTheRowShapesTheRowDescribes($database);

        $before = $this->fingerprint($database);

        [$stdout, $stderr, $status] = $this->runScript($database);

        $this->assertSame(0, $status, "The script failed:\n{$stderr}");
        $this->assertSame($before, $this->fingerprint($database),
            'THE CRITERION: "Existing NULL-store rows are COUNTED and reported (not modified)". '
            . "Something in the database changed. Every column of every row and the schema itself are hashed, "
            . "so this fails for a repair as well as for a deletion -- repairing them is the owner's decision, "
            . "not this script's.\n{$stdout}");
        $this->assertStringContainsString('Nothing was modified', $stdout,
            'The script no longer tells the operator that it changed nothing, which is the sentence that makes the output safe to act on.');
    }

    public function test_an_empty_table_reports_zero_rather_than_saying_nothing(): void
    {
        $database = $this->database();

        [$stdout, , $status] = $this->runScript($database);

        $this->assertSame(0, $status);
        $this->assertStringContainsString('orders with no store (store_id NULL or 0): 0 of 0', $stdout,
            "A clean database must still produce the figure, so the owner can record a measured zero rather than an absent run.\n{$stdout}");
    }

    public function test_a_connection_with_no_orders_table_fails_loudly_instead_of_printing_a_reassuring_zero(): void
    {
        $database = $this->database(withOrdersTable: false);

        [$stdout, $stderr, $status] = $this->runScript($database);

        // The dangerous outcome is a confident "0" taken from the wrong database. The script must
        // refuse, name the connection, and exit non-zero.
        $this->assertSame(2, $status, "Expected exit 2 on a connection with no orders table.\n{$stdout}{$stderr}");
        $this->assertStringContainsString('orders table does not exist', $stderr, $stderr);
        $this->assertStringNotContainsString('orders with no store', $stdout,
            'A count was printed for a database with no orders table.');
    }

    public function test_every_database_call_the_script_makes_is_in_the_read_only_allowlist(): void
    {
        $source = $this->sourceWithoutComments(self::SCRIPT);

        $this->assertNotSame('', trim($source), 'PREMISE: the script read as empty after comments were stripped.');

        preg_match_all('/(?:->|::)([A-Za-z_][A-Za-z0-9_]*)\s*\(/', $source, $calls);

        $offenders = array_values(array_unique(array_diff(
            $calls[1],
            self::READ_ONLY_CALLS,
            // Not database calls: the framework bootstrap and PHP itself.
            ['make', 'bootstrap', 'class']
        )));

        sort($offenders);

        $this->assertSame([], $offenders,
            "The script calls " . count($offenders) . " method(s) this census does not know to be read-only: "
            . implode(', ', $offenders) . ".\n"
            . "This is a SAFE-SET census on purpose (CLAUDE.md §3): a list of dangerous spellings is always\n"
            . "short by the one nobody thought of, so anything not named in READ_ONLY_CALLS fails here by\n"
            . "default. If the new call really is read-only, add it to that constant in the same change and\n"
            . "say why. If it writes, the script has stopped satisfying P1-PLT-02's second criterion and the\n"
            . "row must be re-opened rather than the test relaxed.");
    }

    /*
     * ---------------------------------------------------------------------------------------------
     *  THE OTHER HALF OF THE ROW: THE WRITERS. PINNED HERE BECAUSE NOTHING PINNED IT.
     * ---------------------------------------------------------------------------------------------
     *
     * `P1-PLT-02`'s first criterion is *"Neither writer can persist an order with a NULL store_id"*,
     * and the audit scored it PROVEN -- against the code as it stood, by reading it. The FIX is
     * real: `MercadoPaymentController` and `SkrillPaymentController` write `PlanOrder::create(...)`
     * where they used to write a blank host `Order`. But **no test asserted the property**, and a
     * repair that nothing pins is one careless edit from coming back; the row is also explicitly
     * load-bearing for any future tightening of `null_tenant`, which is still `open`.
     *
     * The two cases below pin it from both sides, and they are deliberately a different question
     * from `tests/Unit/Database/OrderSourceWriterCensusTest`, which counts every host-`Order`
     * writer in `app/` and requires each to stamp a SOURCE. That census would not notice a writer
     * that stamped a source and omitted the tenant.
     *
     * SCOPE, STATED SO THE PASS IS NOT OVER-READ: these two cases cover the `Order::create([...])`
     * MASS-ASSIGNMENT form -- the shape that produced the orphans, in the row's own words
     * *"`Order::create(['plan_name' => ..., 'plan_id' => ...])` -- the HOST order model, which keeps
     * only the columns it lists"*. The `new Order()`-then-`save()` writers are the other 17 of the
     * 20 that census measures and are its business, not this one's.
     */

    /** Every real host-`Order` mass-create in `app/`, as `Class::method => the argument list`. */
    private function hostOrderMassCreates(): array
    {
        $sites = [];

        foreach ($this->applicationFiles() as $relative) {
            $source = $this->sourceWithoutComments($relative);
            $offset = 0;

            while (($at = strpos($source, 'Order::create(', $offset)) !== false) {
                $offset = $at + 1;

                // `PlanOrder::create(` and any other `*Order::create(` is a DIFFERENT model. The
                // host model is the bare `Order` (or `\App\Models\Order`), so the character before
                // the match must not be a name character or a backslash-name.
                $before = $at === 0 ? '' : substr($source, max(0, $at - 32), min(32, $at));

                if (! $this->theNameEndingHereIsTheHostOrder($before . 'Order')) {
                    continue;
                }

                $line = substr_count(substr($source, 0, $at), "\n") + 1;

                // Walk to the matching close parenthesis so the window is the call's own argument
                // list and cannot run into the next statement.
                $depth = 0;
                $end = $start = strpos($source, '(', $at);

                for ($i = $start; $i < strlen($source); $i++) {
                    if ($source[$i] === '(') {
                        $depth++;
                    } elseif ($source[$i] === ')') {
                        $depth--;

                        if ($depth === 0) {
                            $end = $i;
                            break;
                        }
                    }
                }

                $sites[$relative . ' (' . $line . ')'] = substr($source, $start, $end - $start + 1);
            }
        }

        return $sites;
    }

    /**
     * Is the name ending this text the HOST `Order` model, rather than `PlanOrder` or a variable?
     *
     * NO REGEX, DELIBERATELY. The names to be told apart are `Order`, `App\Models\Order` with
     * either leading-backslash spelling, and `PlanOrder`; a pattern that distinguishes them needs a
     * backslash character class, which is several levels of escaping deep inside a PHP
     * single-quoted string and whose first draft here did not compile at all. Walking the
     * identifier characters backwards cannot be got wrong that way.
     */
    private function theNameEndingHereIsTheHostOrder(string $before): bool
    {
        $name = '';

        for ($i = strlen($before) - 1; $i >= 0; $i--) {
            $character = $before[$i];

            if (ctype_alnum($character) || $character === '_' || $character === '\\') {
                $name = $character . $name;

                continue;
            }

            break;
        }

        return in_array($name, ['Order', '\\Order', 'App\\Models\\Order', '\\App\\Models\\Order'], true);
    }

    /** Does this source mass-create or construct the HOST `Order` model anywhere? */
    private function namesTheHostOrderModel(string $source): bool
    {
        foreach (['::create(' => false, '(' => true] as $suffix => $needsNew) {
            $shape = 'Order' . $suffix;
            $offset = 0;

            while (($at = strpos($source, $shape, $offset)) !== false) {
                $offset = $at + 1;

                $head = substr($source, 0, $at + strlen('Order'));

                if (! $this->theNameEndingHereIsTheHostOrder($head)) {
                    continue;
                }

                if ($needsNew) {
                    // `Order(` is only a construction when `new` precedes the name; otherwise it is
                    // a call such as `$this->buildOrder(` -- already excluded by the name check --
                    // or a nested `Order(` inside a longer expression.
                    $prefix = rtrim(substr($head, 0, strlen($head) - strlen('Order')), '\\');

                    if (! str_ends_with(rtrim($prefix), 'new')
                        && ! str_ends_with(rtrim(preg_replace('/App.Models$/', '', $prefix) ?? ''), 'new')) {
                        continue;
                    }
                }

                return true;
            }
        }

        return false;
    }

    public function test_every_host_order_mass_create_in_the_application_names_a_store_id(): void
    {
        $sites = $this->hostOrderMassCreates();

        $this->assertNotSame([], $sites,
            'PREMISE: no host-Order mass-create was found in app/ at all, so this census is measuring nothing. '
            . 'The matcher, not the application, is what changed.');

        $missing = [];

        foreach ($sites as $site => $arguments) {
            if (! str_contains($arguments, "'store_id'") && ! str_contains($arguments, '"store_id"')) {
                $missing[] = $site;
            }
        }

        $this->assertSame([], $missing,
            "P1-PLT-02's first criterion: a host-Order mass-create that does not name store_id writes NULL, "
            . "because `orders.store_id` is nullable and the model keeps only the columns it is given.\n"
            . 'Sites: ' . implode(', ', $missing) . "\n"
            . 'Name the tenant from the authenticated principal or the resolved store -- never from request input, '
            . 'which CLAUDE.md records as four separate defects.');
    }

    public function test_no_plan_purchase_branch_writes_a_host_order(): void
    {
        /*
         * THE QUESTION IS PER-METHOD, AND THE FIRST DRAFT OF THIS CASE GOT IT WRONG IN A WAY WORTH
         * RECORDING, because the wrong version was the intuitive one. It asked whether a
         * plan-payment CONTROLLER writes a host `Order` anywhere in the file, and reported SEVEN
         * offenders: `AuthorizeNetPaymnetController`, `CinetPayController`, `EasebuzzController`,
         * `KhaltiPaymnetController`, `NMIPayController`, `PaiementProPaymentController` and
         * `PayUPaymentController`. Every one of them is CORRECT: these gateway controllers do
         * double duty, and their storefront-checkout methods write a host order on purpose --
         * `KhaltiPaymnetController` sets `$order->store_id = $store->id` immediately before
         * `$order->save()`, read to confirm it. A file-level census would have had to declare all
         * seven as exceptions, and an exception list that long hides the next real one.
         *
         * So the signal is the METHOD that upgrades a plan -- the one that calls `assignPlan(` --
         * and the rule is that such a method must not write the host order model. That is exactly
         * `P1-PLT-02`'s first criterion, and it stays true however many storefront writers the
         * same class gains.
         */
        $planMethods = $this->methodsNaming(['assignPlan(']);

        $this->assertGreaterThan(10, count($planMethods),
            'PREMISE: fewer than eleven methods in app/ call assignPlan(), so this census is looking at the '
            . 'wrong signal and would pass by finding nothing. ' . count($planMethods) . ' found.');

        foreach (['MercadoPaymentController', 'SkrillPaymentController'] as $named) {
            $this->assertNotEmpty(
                array_filter(array_keys($planMethods), fn (string $site): bool => str_starts_with($site, $named . '::')),
                "PREMISE: {$named} -- one of the two writers the row names -- has no method calling assignPlan() in "
                . 'this census, so a regression in it would pass unseen.'
            );
        }

        $offenders = [];

        foreach ($planMethods as $site => $body) {
            if ($this->namesTheHostOrderModel($body)) {
                $offenders[] = $site;
            }
        }

        sort($offenders);

        $this->assertSame([], $offenders,
            "P1-PLT-02's first criterion. A plan sale is a `plan_orders` row. The host `Order` model keeps only\n"
            . "the columns it is given, so a plan purchase written through it lands as a blank order with\n"
            . "store_id NULL, no customer and no lines -- the rows `report-null-store-orders.php` counts, and the\n"
            . "rows `NullStoreOrderExposureTest` showed being served to a staff member with no resolved store.\n"
            . 'Offending methods: ' . implode(', ', $offenders));
    }

    public function test_no_raw_statement_verb_reaches_the_connection(): void
    {
        $source = $this->sourceWithoutComments(self::SCRIPT);

        foreach (['DB::statement', 'DB::unprepared', 'DB::insert', 'DB::update', 'DB::delete', 'PDO', '->exec('] as $verb) {
            $this->assertStringNotContainsString($verb, $source,
                "The script reaches the connection through {$verb}, which the allowlist census above cannot see into. "
                . 'A read-only script must not issue statements.');
        }
    }
}
