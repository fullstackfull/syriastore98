<?php

namespace Tests\Feature\Security;

use App\Http\Middleware\AdminApiLog;
use App\Http\Middleware\APILog;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/**
 * SAFE, BOUNDED, ALLOWLISTED API LOGGING -- the owner's ruling on security evidence pack §3.23.
 * =================================================================================================
 *
 * WHAT WAS MEASURED. `AdminApiLog::terminate()` wrote the ENTIRE JSON response body of every
 * `api/admin` response into the `API_log` channel (daily, 15-day retention), and
 * `RedactsApiLogFields::scrubbedResponseBody()` redacted **by key NAME only, with no size cap**. So
 * a merchant listing their segments put up to 25 `customer_segments.name` values on disk, and the
 * pick-list wave put its SKU names and order references there. Internal segment names are exactly
 * the examples `ProgrammeTier`'s own docblock gives of what must not be disclosed -- "Whales",
 * "High refund rate", "Chase in January" -- and the owner's PRICE-006 ruling forbids disclosing
 * customer-segment definitions and internal commercial configuration.
 *
 * WHY A DENYLIST COULD NOT CLOSE IT. The same lesson CLAUDE.md §3 records twice: a list of
 * dangerous spellings is always short by the one nobody thought of (a concatenation census keyed on
 * dangerous shapes reported ONE dynamic raw-SQL site where there were FIFTEEN). `name`, `sku`,
 * `reference`, `variant_name`, `benefit`, `definition` and every key a future handler invents are
 * each one more spelling. So the set is INVERTED: a value reaches the log only when its key is on
 * `RedactsApiLogFields`'s allowlist, and an unknown key is omitted BY DEFAULT.
 *
 * WHAT THIS TEST REFUSES TO LET THE FIX DO. `.github/SECURITY-DIFF-REVIEW.md` question 4 is "is any
 * audit, logging or compliance emission removed, skipped, or made conditional?" and question 5 is
 * "does any failure become silent?". Narrowing the CONTENT must not remove the RECORD, so
 * `test_the_record_of_the_call_still_reaches_the_channel` asserts the emission itself -- and every
 * "nothing sensitive is logged" assertion below is paired with one that something diagnostic still
 * is, because an empty log satisfies the first half perfectly.
 *
 * DRIVEN THROUGH THE REAL CHANNEL. The `API_log` channel is pointed at a file of this test's own and
 * the bytes are read back off disk, because the finding is about what lands in
 * `storage/logs/api-*.log`, not about what a method returns. `terminate()` is called directly: it is
 * a terminable middleware and no HTTP test can show what it wrote.
 */
class ApiLogPayloadBoundaryTest extends TestCase
{
    /** The bytes the loggers actually wrote, read back through the real Monolog channel. */
    private function captured(callable $write): string
    {
        $path = storage_path('logs/api-log-boundary-' . bin2hex(random_bytes(8)) . '.log');

        config(['logging.channels.API_log' => ['driver' => 'single', 'path' => $path, 'level' => 'debug']]);
        Log::forgetChannel('API_log');

        try {
            $write();
        } finally {
            Log::forgetChannel('API_log');
        }

        $written = is_file($path) ? (string) file_get_contents($path) : '';
        @unlink($path);

        return $written;
    }

    private function adminLog(array $payload, array $input = [], string $uri = 'api/admin/customer-segments', string $method = 'GET'): string
    {
        return $this->captured(fn () => (new AdminApiLog())->terminate(
            Request::create($uri, $method, $input),
            response()->json($payload)
        ));
    }

    /** The 25-row page the finding measured, names and all. */
    private function segmentPage(): array
    {
        $rows = [];

        for ($i = 1; $i <= 25; $i++) {
            $rows[] = [
                'id' => 400 + $i,
                'name' => 'SEGMENT-NAME-FIXTURE-' . $i,
                'kind' => 'dynamic',
                'kind_label' => 'Dynamic',
                'is_dynamic' => true,
                'rule_missing' => false,
                'customers_count' => 7,
                'tier' => [
                    'published' => true,
                    'public_name' => 'TIER-PUBLIC-NAME-FIXTURE',
                    'rank' => 3,
                    'shown_to_shoppers' => true,
                ],
            ];
        }

        return ['status' => 1, 'message' => 'customer segments', 'data' => [
            'store_id' => 9,
            'segments' => $rows,
            'pagination' => ['total' => 25, 'current_page' => 1, 'per_page' => 25, 'last_page' => 1],
        ]];
    }

    // ---- the emission itself ---------------------------------------------------------------------

    public function test_the_record_of_the_call_still_reaches_the_channel(): void
    {
        Auth::guard('web')->setUser((new User())->forceFill(['id' => 77, 'type' => 'admin']));

        $log = $this->adminLog($this->segmentPage());

        $this->assertStringContainsString('API START', $log, 'The emission was removed, which trades one finding for a worse one.');
        $this->assertStringContainsString('API END', $log);
        $this->assertStringContainsString('api/admin/customer-segments', $log, 'The route is gone from the log.');
        $this->assertStringContainsString('"method":"GET"', $log, 'The method is gone from the log.');
        $this->assertStringContainsString('"http_status":200', $log, 'The HTTP status is gone from the log.');
        $this->assertStringContainsString('"status":1', $log, 'The envelope status -- the success/failure bit -- is gone.');
        $this->assertStringContainsString('"message":"customer segments"', $log, 'The error classification is gone.');
        $this->assertStringContainsString('User#77', $log, 'The principal is gone from the log: an incident response cannot attribute the call.');
        $this->assertStringContainsString('"guard":"web"', $log);
        $this->assertStringContainsString('duration_ms', $log, 'The timing is gone from the log.');
    }

    public function test_the_admin_logger_is_still_on_the_admin_routes(): void
    {
        $route = $this->app['router']->getRoutes()->match(Request::create('api/admin/customer-segments', 'GET'));

        /*
         * THE ROUTE CARRIES THE ALIAS, not the class -- `->middleware(['AdminApiLog', ...])` -- so
         * the mapping is asserted as well: an alias pointing at some other class would leave this
         * test green while the narrowing below ran on a class no route uses.
         */
        $this->assertContains('AdminApiLog', $route->gatherMiddleware(),
            'The logger came off the route, so there is no emission to narrow.');
        $this->assertSame(AdminApiLog::class, $this->app['router']->getMiddleware()['AdminApiLog'] ?? null,
            'The AdminApiLog alias no longer resolves to the class this test narrows.');
        $this->assertTrue(method_exists(AdminApiLog::class, 'terminate'), 'terminate() is how the emission happens at all.');
    }

    // ---- what must not be there -------------------------------------------------------------------

    public function test_a_segment_list_response_leaves_no_segment_name_in_the_log(): void
    {
        $log = $this->adminLog($this->segmentPage());

        for ($i = 1; $i <= 25; $i++) {
            $this->assertStringNotContainsString('SEGMENT-NAME-FIXTURE-' . $i, $log,
                "customer_segments.name #{$i} reached storage/logs/api-*.log -- PRICE-006 material on a 15-day retention.");
        }

        $this->assertStringNotContainsString('TIER-PUBLIC-NAME-FIXTURE', $log, 'The tier public name reached the log.');

        // the other direction: the call is still legible
        $this->assertStringContainsString('"store_id":9', $log, 'The tenant discriminator is gone: the log cannot say whose call this was.');
        $this->assertStringContainsString('"id":401', $log, 'The row ids are gone: nothing can be correlated to the rows served.');
        $this->assertStringContainsString('"customers_count":7', $log, 'A result count is gone.');
    }

    public function test_a_pick_list_wave_leaves_no_sku_name_or_order_reference_in_the_log(): void
    {
        $log = $this->adminLog([
            'status' => 1,
            'message' => 'order pick list',
            'data' => [
                'store_id' => 3,
                'locale' => 'ar',
                'rtl' => true,
                'orders' => [
                    ['id' => 11, 'reference' => 'ORDER-REFERENCE-FIXTURE-A'],
                    ['id' => 12, 'reference' => 'ORDER-REFERENCE-FIXTURE-B'],
                ],
                'skus' => [[
                    'product_id' => 5,
                    'variant_id' => 0,
                    'name' => 'SKU-NAME-FIXTURE-1',
                    'variant_name' => 'VARIANT-NAME-FIXTURE-1',
                    'code' => 'SKU-CODE-FIXTURE-1',
                    'quantity' => 4,
                    'backorder' => false,
                    'orders' => ['ORDER-REFERENCE-FIXTURE-A'],
                ]],
                'units' => 4,
                'distinct' => 1,
                'returned' => 0,
                'refused' => 1,
                'max_orders' => 50,
            ],
        ], [], 'api/admin/orders/pick-list');

        foreach ([
            'SKU-NAME-FIXTURE-1',
            'VARIANT-NAME-FIXTURE-1',
            'SKU-CODE-FIXTURE-1',
            'ORDER-REFERENCE-FIXTURE-A',
            'ORDER-REFERENCE-FIXTURE-B',
        ] as $sentinel) {
            $this->assertStringNotContainsString($sentinel, $log, "`{$sentinel}` reached the API log.");
        }

        // and the wave is still countable, which is what an operator reads the log for
        $this->assertStringContainsString('"units":4', $log);
        $this->assertStringContainsString('"distinct":1', $log);
        $this->assertStringContainsString('"refused":1', $log);
        $this->assertStringContainsString('"product_id":5', $log);
    }

    /**
     * THE WHOLE POINT OF INVERTING THE SET. A key nobody has thought of yet must be excluded without
     * anybody adding it to a list -- that is the property a denylist cannot have.
     */
    public function test_an_unknown_key_is_omitted_because_the_list_is_an_allowlist(): void
    {
        $log = $this->adminLog(['status' => 1, 'message' => 'ok', 'data' => [
            'id' => 5,
            'internal_margin_note' => 'UNTHOUGHT-OF-KEY-FIXTURE',
            'whatever_ships_next_quarter' => ['nested' => 'UNTHOUGHT-OF-NESTED-FIXTURE'],
        ]]);

        $this->assertStringNotContainsString('UNTHOUGHT-OF-KEY-FIXTURE', $log,
            'An unknown key was logged, so the set is still a denylist: it is short by whatever nobody listed.');
        $this->assertStringNotContainsString('UNTHOUGHT-OF-NESTED-FIXTURE', $log, 'An unknown nested key was logged.');

        // the key NAMES stay -- a responder needs to know the field travelled, just not what was in it
        $this->assertStringContainsString('internal_margin_note', $log, 'The field names are gone too, which is more than was asked and less useful.');
        $this->assertStringContainsString('"id":5', $log, 'Premise: an allowlisted neighbour on the same payload still reaches the log.');
    }

    public function test_a_credential_named_key_in_the_response_is_still_redacted(): void
    {
        $log = $this->adminLog(['status' => 1, 'message' => 'ok', 'data' => [
            'token' => 'PLAINTEXT-TOKEN-FIXTURE',
            'password' => 'PLAINTEXT-PASSWORD-FIXTURE',
            'cardNumber' => '4111111111111111',
        ]]);

        foreach (['PLAINTEXT-TOKEN-FIXTURE', 'PLAINTEXT-PASSWORD-FIXTURE', '4111111111111111'] as $sentinel) {
            $this->assertStringNotContainsString($sentinel, $log, "`{$sentinel}` reached the API log.");
        }

        $this->assertStringContainsString('[REDACTED]', $log,
            'The credential predicate stopped running: an allowlist alone would omit these for the wrong reason, and the deny must stay the one that names them.');
    }

    // ---- the bound ----------------------------------------------------------------------------

    /**
     * THE BYTE CAP, which the item cap does not reach: a WIDE object is not a list, so every one of
     * its keys is described. A settings door answers exactly this shape.
     */
    public function test_an_oversized_body_is_truncated_and_says_so(): void
    {
        $wide = [];

        for ($i = 0; $i < 400; $i++) {
            $wide['setting_' . $i] = 'SETTING-VALUE-FIXTURE-' . $i;
        }

        $log = $this->adminLog(['status' => 1, 'message' => 'ok', 'data' => $wide]);

        $this->assertStringContainsString('[LOG BOUND: truncated to', $log,
            'There is no size cap, so one response can still push every other line out of a 15-day log.');
        $this->assertStringContainsString('of 1', $log, 'The truncation does not say how much it dropped.');
        $this->assertLessThan(8000, strlen($log),
            'The log line is unbounded: a 400-key payload wrote more than a bounded logger may.');
        $this->assertStringNotContainsString('SETTING-VALUE-FIXTURE-1', $log, 'Premise: the values were omitted before the line was even measured.');
    }

    /**
     * THE ITEM CAP, which is the one that fires on the shape §3.23 measured -- a page of rows. It
     * bounds the line AND keeps the count, which is the half of the log that must survive.
     */
    public function test_a_huge_collection_cannot_fill_the_log(): void
    {
        $rows = [];

        for ($i = 0; $i < 1000; $i++) {
            $rows[] = ['id' => $i, 'quantity' => $i, 'kind' => 'row'];
        }

        /*
         * DELIBERATELY UNDER 256KB of raw body. The three bounds fire in order, and a bigger
         * fixture would prove the wrong one: above `MAX_SUMMARISABLE_BYTES` the body is never
         * decoded (the test below drives that), so nothing would reach the per-collection cap at
         * all -- measured, with `range(1, 40000)`, which is a ~290KB response.
         */
        $log = $this->adminLog(['status' => 1, 'message' => 'ok', 'data' => ['ids' => range(1, 20000), 'rows' => $rows]]);

        $this->assertLessThan(3000, strlen($log),
            'A 20,000-element payload was written out at length: the per-collection bound did not fire.');
        $this->assertStringContainsString('more of 20000', $log, 'The true size of the collection is gone, and the size is the diagnostic.');
        $this->assertStringContainsString('more of 1000', $log);
    }

    public function test_a_body_too_large_to_summarise_is_not_decoded(): void
    {
        $log = $this->captured(fn () => (new AdminApiLog())->terminate(
            Request::create('api/admin/customer-segments', 'GET'),
            response()->make(json_encode(['data' => str_repeat('ABCDEFGH', 40000)]), 200, ['Content-Type' => 'application/json'])
        ));

        $this->assertStringContainsString('not summarised', $log,
            'A 320KB body was decoded into memory and walked; the cap must refuse the work, not only the output.');
        $this->assertStringNotContainsString('ABCDEFGHABCDEFGH', $log);
        $this->assertStringContainsString('API END', $log, 'The record of the call must survive a body too big to summarise.');
    }

    public function test_a_long_allowlisted_string_is_capped(): void
    {
        $log = $this->adminLog(['status' => 1, 'message' => str_repeat('M', 400), 'data' => ['id' => 1]]);

        $this->assertStringContainsString('chars]', $log, 'An allowlisted key is a hole of unbounded size if its value is not capped.');
        $this->assertStringNotContainsString(str_repeat('M', 200), $log, 'The whole 400-character message reached the log.');
        $this->assertStringContainsString('MMMM', $log, 'Premise: the head of the message still reaches the log, so the classification survives.');
    }

    public function test_a_collection_reports_its_true_size_without_its_contents(): void
    {
        $log = $this->adminLog($this->segmentPage());

        $this->assertStringContainsString('more of 25', $log,
            'The page size is gone: "result counts" is exactly what the log must keep when the rows go.');
    }

    // ---- the request leg, and the twin ----------------------------------------------------------

    public function test_the_request_input_is_allowlisted_on_the_same_terms(): void
    {
        $log = $this->adminLog(
            ['status' => 1, 'message' => 'ok', 'data' => ['id' => 9]],
            ['product_id' => 9, 'name' => 'PRODUCT-NAME-ON-THE-REQUEST-FIXTURE', 'sku' => 'SKU-ON-THE-REQUEST-FIXTURE', 'page' => 2],
            'api/admin/product',
            'POST'
        );

        $this->assertStringNotContainsString('PRODUCT-NAME-ON-THE-REQUEST-FIXTURE', $log,
            'The same material travels on the REQUEST of every create/update door; fixing only the response half leaves the leak.');
        $this->assertStringNotContainsString('SKU-ON-THE-REQUEST-FIXTURE', $log);
        $this->assertStringContainsString('"product_id":9', $log, 'Premise: the request is still logged -- the ids a responder reproduces the call with survive.');
        $this->assertStringContainsString('"page":2', $log);
    }

    /**
     * THE TWIN. P1-SEC-16's own finding was that `APILog` had been fixed and `AdminApiLog` had not,
     * so the same leak ran for months on the higher-privilege surface. One predicate, two sinks.
     */
    public function test_the_storefront_logger_narrows_the_same_way(): void
    {
        $log = $this->captured(fn () => (new APILog())->terminate(
            Request::create('api/demo-store/user-detail', 'POST', ['first_name' => 'SHOPPER-NAME-FIXTURE']),
            response()->json(['status' => 1, 'message' => 'ok', 'data' => [
                'id' => 4,
                'email' => 'shopper-FIXTURE@example.test',
                'address' => 'ADDRESS-FIXTURE, 12 Example Street',
                'mobile' => '0999000111',
            ]])
        ));

        foreach (['SHOPPER-NAME-FIXTURE', 'shopper-FIXTURE@example.test', 'ADDRESS-FIXTURE', '0999000111'] as $sentinel) {
            $this->assertStringNotContainsString($sentinel, $log, "`{$sentinel}` reached the API log from the storefront logger.");
        }

        $this->assertStringContainsString('API START', $log, 'The storefront emission was removed instead of narrowed.');
        $this->assertStringContainsString('"id":4', $log);
    }
}
