<?php

namespace Tests\Feature\Security;

use App\Models\User;
use App\Services\ScrubbedLaraBug;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request as HttpRequest;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Schema;
use LaraBug\Http\Client;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * P1-SEC-14 -- THE ERROR TRACKER POSTED THE REQUEST'S SECRETS TO A THIRD PARTY.
 * =============================================================================
 *
 * vendor/larabug/larabug builds, for every exception it is asked to report, a payload that carries the full URL with its query string,
 * the DECRYPTED cookies (the session id, `remember_web_*`), the raw `cookie` header, `Session::all()`, `Request::all()`, old input and the
 * signed-in user's `toArray()`; Client::report POSTs it to config('larabug.server') whether or not LB_KEY is set. Its only protection is a
 * key-NAME glob (`config/larabug.php` `blacklist`).
 *
 * ORACLE: the array the real LaraBug classes hand to Client::report -- captured by a Client subclass, so the leak IS what is asserted on.
 * Not a mock of getExceptionData: the real `handle()` runs, with a real exception, a real request and a real signed-in User. Each secret is
 * a sentinel (a string that appears nowhere else in the payload), and the assertion is "this sentinel is not in the serialised payload".
 *
 * POSITIVE CONTROLS: the payload still carries the exception class, file, line, route and a harmless parameter, so "nothing leaked" cannot
 * pass by the tracker having been switched off.
 */
class LaraBugPayloadTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const SESSION_ID = 'SESSIONID-SENTINEL-77310';
    private const REMEMBER = 'REMEMBER-SENTINEL-55821';
    private const CARD = '4111111111116024';
    private const SECRET = 'FIXTURE-SECRETKEY-SENTINEL-90417';
    private const EXPIRY = 'EXPIRY-SENTINEL-1229';
    private const QUERY_TOKEN = 'QUERYTOKEN-SENTINEL-30192';
    private const BOUND_CARD = '5555444433332201';
    private const USER_SECRET = 'FIXTURE-GOOGLE2FA-SENTINEL-66205';
    // A constant, never a literal beside the throw: the payload carries the source lines around the exception, this file's included.
    private const USER_EMAIL = 'sentinel-user-email@example.test';

    /** @var array|null the argument of the last Client::report call */
    public ?array $reported = null;

    private function tracker(): ScrubbedLaraBug
    {
        $test = $this;

        $client = new class ('login', 'project', $test) extends Client {
            public function __construct(string $login, string $project, private $test)
            {
                parent::__construct($login, $project);
            }

            public function report($exception)
            {
                $this->test->reported = $exception;

                return null;
            }
        };

        // The class under test is built exactly as AppServiceProvider builds it; only the transport differs.
        return new ScrubbedLaraBug($client);
    }

    /**
     * "Enabled" means BOTH gates open: the environment is listed, and an account is configured.
     * The keys are part of it because ScrubbedLaraBug::isConfigured() refuses to report without
     * them -- see test_an_unkeyed_tracker_posts_nothing_at_all for why that gate exists.
     */
    private function enableTracker(): void
    {
        config([
            'larabug.environments' => ['testing'],
            'larabug.sleep' => 0,
            'larabug.except' => [],
            'larabug.login_key' => 'FIXTURE-LB-KEY',
            'larabug.project_key' => 'FIXTURE-LB-PROJECT',
            /*
             * THE OWNER'S OUTBOUND SWITCH, ON, BECAUSE THIS FILE'S SUBJECT IS THE PAYLOAD.
             *
             * `larabug.outbound_enabled` defaults to FALSE everywhere (the owner's P1-SEC-14
             * decision: nothing is transmitted until the protection below has been verified). Every
             * test in this file exists to assert WHAT WOULD BE SENT if it were on -- the scrubbing,
             * the blacklist, the user shape -- and with it off the reporter correctly refuses before
             * building a payload, so there would be nothing to assert against.
             *
             * Turning it on HERE and nowhere else is the honest arrangement: the production default
             * stays off and is asserted separately by
             * test_outbound_reporting_is_off_unless_explicitly_enabled, while the scrubbing keeps
             * being measured so the protection is ready the day the owner verifies it.
             */
            'larabug.outbound_enabled' => true,
        ]);
    }

    /** Make $request the request the facades read, with a session, as the framework does during a live request. */
    private function bindRequest(HttpRequest $request, array $session = []): void
    {
        $request->setLaravelSession($this->app['session.store']);

        foreach ($session as $key => $value) {
            $this->app['session.store']->put($key, $value);
        }

        $this->app->instance('request', $request);
        \Illuminate\Support\Facades\Request::swap($request);
    }

    private function payload(): string
    {
        $this->assertNotNull($this->reported, 'The tracker reported nothing: the test did not reach Client::report.');

        return serialize($this->reported);
    }

    private function assertAbsent(array $secrets, string $payload, string $context): void
    {
        foreach ($secrets as $secret) {
            $this->assertStringNotContainsString($secret, $payload,
                "{$context}: '{$secret}' was in the payload LaraBug posts to the tracker.");
        }
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->enableTracker();
        $this->reported = null;
    }

    // =========================================================================================
    //  PREMISE
    // =========================================================================================

    /** The binding the application actually resolves is the scrubbing subclass, not the package's. */
    public function test_the_container_resolves_the_scrubbing_tracker(): void
    {
        $this->assertInstanceOf(ScrubbedLaraBug::class, $this->app->make('larabug'));
        $this->assertSame($this->app->make('larabug'), $this->app->make('larabug'), 'singleton, as the package binds it');
    }

    /** The log channel the package registers resolves the same binding, so a reported log record is scrubbed too. */
    public function test_the_log_channel_handler_uses_the_container_binding(): void
    {
        $handler = new \LaraBug\Logger\LaraBugHandler($this->app['larabug']);
        $property = (new \ReflectionClass($handler))->getProperty('laraBug');
        $property->setAccessible(true);

        $this->assertInstanceOf(ScrubbedLaraBug::class, $property->getValue($handler));
    }

    // =========================================================================================
    //  THE PAYLOAD: SECRETS CARRIED BY THE REQUEST
    // =========================================================================================

    public function test_cookies_session_card_and_gateway_secrets_are_not_posted(): void
    {
        $request = HttpRequest::create(
            '/store-a/checkout?harmless=1',
            'POST',
            [
                'nmi_card_number' => self::CARD,
                'cardNumber' => self::CARD,
                'cc_number' => self::CARD,
                'exp_month' => self::EXPIRY,
                'expiry' => self::EXPIRY,
                'stripe_secret_key' => self::SECRET,
                'harmless_param' => 'visible-value',
            ],
            [
                'store_syria_session' => self::SESSION_ID,
                'remember_web_59ba36addc2b2f9401580f014c7f58ea4e30989d' => self::REMEMBER,
            ],
            [],
            ['HTTP_COOKIE' => 'store_syria_session=' . self::SESSION_ID . '; remember_web_x=' . self::REMEMBER]
        );
        $this->bindRequest($request, ['_token' => 'CSRFTOKEN-SENTINEL-1', 'login_web_x' => 4242]);

        $this->tracker()->handle(new \RuntimeException('checkout failed'));

        $payload = $this->payload();

        $this->assertAbsent(
            [self::SESSION_ID, self::REMEMBER, self::CARD, self::SECRET, self::EXPIRY],
            $payload,
            'request carrying cookies, a card and a gateway secret'
        );

        // Positive controls: the report is still useful. Asserted on the FIELDS -- the payload also carries the source lines around the
        // throw (this file's own text), so a substring check on the whole payload would pass whatever the scrubber did.
        $this->assertSame('checkout failed', $this->reported['exception']['exception']);
        $this->assertSame(\RuntimeException::class, $this->reported['exception']['class']);
        $this->assertSame('visible-value', $this->reported['exception']['storage']['PARAMETERS']['harmless_param'], 'a harmless parameter must survive');
        $this->assertStringContainsString('/store-a/checkout', $this->reported['exception']['fullUrl']);
    }

    public function test_a_secret_in_the_query_string_is_not_posted_in_the_url(): void
    {
        $request = HttpRequest::create('/store-a/pay?api_token=' . self::QUERY_TOKEN . '&secret=' . self::SECRET . '&page=3', 'GET');
        $this->bindRequest($request);

        $this->tracker()->handle(new \RuntimeException('boom'));

        $payload = $this->payload();

        $this->assertAbsent([self::QUERY_TOKEN, self::SECRET], $payload, 'secrets in the query string');
        $this->assertStringContainsString('page=3', $this->reported['exception']['fullUrl'], 'a harmless query value must survive');
        $this->assertStringContainsString('/store-a/pay', $this->reported['exception']['fullUrl']);
    }

    /**
     * A value too short to be scrubbed as a VALUE (see MIN_SECRET_LENGTH) is still removed from the URL by its KEY.
     */
    public function test_a_short_secret_in_the_query_string_is_filtered_by_its_key(): void
    {
        $this->bindRequest(HttpRequest::create('/store-a/verify?pin=4821&page=3', 'GET'));

        $this->tracker()->handle(new \RuntimeException('boom'));

        $url = $this->reported['exception']['fullUrl'];

        $this->assertStringNotContainsString('4821', $url);
        $this->assertStringContainsString('page=3', $url);
    }

    /**
     * The same secret travelling under an innocent key in the URL (`ref`) while the body sent it under a blacklisted one: the key filter
     * cannot see it, the value scrub does.
     */
    public function test_a_secret_value_under_an_innocent_query_key_is_scrubbed_from_the_url(): void
    {
        $this->bindRequest(HttpRequest::create('/store-a/cb?ref=' . self::SECRET, 'POST', ['stripe_secret_key' => self::SECRET]));

        $this->tracker()->handle(new \RuntimeException('boom'));

        $this->assertStringNotContainsString(self::SECRET, $this->reported['exception']['fullUrl']);
        $this->assertStringContainsString('/store-a/cb?ref=', $this->reported['exception']['fullUrl']);
    }

    /**
     * A QueryException embeds its BOUND VALUES in the message, so the key glob -- which looks at keys -- cannot see a card number that
     * a failing INSERT carried. The value the request sent under a blacklisted key is removed from the message and trace as well.
     */
    public function test_a_value_the_request_sent_as_a_secret_is_removed_from_the_exception_message_and_trace(): void
    {
        $request = HttpRequest::create('/store-a/checkout', 'POST', ['nmi_card_number' => self::BOUND_CARD, 'note' => 'ok']);
        $this->bindRequest($request);

        $exception = new \RuntimeException(
            'SQLSTATE[22001]: Data too long (Connection: mysql, SQL: insert into `orders` (`card`) values (' . self::BOUND_CARD . '))'
        );

        $this->tracker()->handle($exception);

        $payload = $this->payload();

        $this->assertAbsent([self::BOUND_CARD], $payload, 'exception message built from bound values');
        $this->assertStringContainsString('SQLSTATE[22001]', $this->reported['exception']['exception'], 'positive control: the message is still reported');
        $this->assertStringContainsString('values (***)', $this->reported['exception']['exception']);
    }

    /**
     * The trace string embeds the arguments of each frame when `zend.exception_ignore_args` is off (the development default; each string is
     * cut at 15 characters, so only a short secret appears whole -- an OTP, a PIN).
     */
    public function test_a_short_secret_in_a_trace_argument_is_removed_from_the_trace(): void
    {
        // php.ini-production sets both of these the other way (ignore_args On, string_param_max_len 0), which is why a trace
        // there carries no argument at all; the development default is what the tracker sees on a developer's machine.
        $ignore = ini_set('zend.exception_ignore_args', '0');
        $length = ini_set('zend.exception_string_param_max_len', '15');

        try {
            $this->bindRequest(HttpRequest::create('/store-a/verify', 'POST', ['otp' => '482913']));

            $this->tracker()->handle($this->exceptionRaisedWith('482913'));
        } finally {
            ini_set('zend.exception_ignore_args', $ignore === false ? '1' : $ignore);
            ini_set('zend.exception_string_param_max_len', $length === false ? '0' : $length);
        }

        $trace = $this->reported['exception']['error'];

        $this->assertStringContainsString('exceptionRaisedWith(', $trace, 'premise: the trace is the one the helper produced');
        $this->assertStringNotContainsString("exceptionRaisedWith('...')", $trace, 'premise: the arguments were recorded, so the scrub has something to do');
        $this->assertStringNotContainsString('482913', $trace);
    }

    private function exceptionRaisedWith(string $argument): \RuntimeException
    {
        return new \RuntimeException('verification failed');
    }

    /** Several secrets, one containing another: the longer is replaced first, so no tail of it survives. */
    public function test_overlapping_secrets_leave_no_remnant(): void
    {
        $this->bindRequest(HttpRequest::create('/x', 'POST', ['otp' => 'ABC123', 'client_secret' => 'ABC123-TAIL-77001']));

        $this->tracker()->handle(new \RuntimeException('failed for ABC123-TAIL-77001'));

        $message = $this->reported['exception']['exception'];

        $this->assertStringNotContainsString('TAIL-77001', $message);
        $this->assertStringNotContainsString('ABC123', $message);
    }

    /** A JSON body carries numbers as numbers. */
    public function test_numeric_secrets_are_removed_from_the_message(): void
    {
        $this->bindRequest(HttpRequest::create('/x', 'POST', ['otp' => 482913, 'secret_amount' => 1234567.25]));

        $this->tracker()->handle(new \RuntimeException('bad otp 482913 and 1234567.25'));

        $message = $this->reported['exception']['exception'];

        $this->assertStringNotContainsString('482913', $message);
        $this->assertStringNotContainsString('1234567.25', $message);
        $this->assertStringStartsWith('bad otp', $message, 'positive control');
    }

    public function test_a_key_is_matched_whatever_its_case(): void
    {
        $this->bindRequest(HttpRequest::create('/x', 'POST', ['CARD_NUMBER' => self::CARD]));

        $this->tracker()->handle(new \RuntimeException('failed ' . self::CARD));

        $this->assertStringNotContainsString(self::CARD, $this->reported['exception']['exception']);
    }

    // -- every place the request can carry a value ------------------------------------------

    public function test_a_value_carried_only_by_a_cookie_is_removed_from_the_message(): void
    {
        $this->bindRequest(HttpRequest::create('/x', 'GET', [], ['store_syria_session' => self::SESSION_ID]));

        $this->tracker()->handle(new \RuntimeException('invalid session ' . self::SESSION_ID));

        $this->assertStringNotContainsString(self::SESSION_ID, $this->reported['exception']['exception']);
    }

    public function test_a_value_carried_only_by_a_header_is_removed_from_the_message(): void
    {
        $this->bindRequest(HttpRequest::create('/x', 'GET', [], [], [], ['HTTP_AUTHORIZATION' => 'Bearer ' . self::SECRET]));

        $this->tracker()->handle(new \RuntimeException('rejected: Bearer ' . self::SECRET));

        $this->assertStringNotContainsString(self::SECRET, $this->reported['exception']['exception']);
    }

    public function test_a_value_carried_only_by_the_session_is_removed_from_the_message(): void
    {
        $this->bindRequest(HttpRequest::create('/x', 'GET'), ['payment_secret' => self::SECRET]);

        $this->tracker()->handle(new \RuntimeException('could not charge with ' . self::SECRET));

        $this->assertStringNotContainsString(self::SECRET, $this->reported['exception']['exception']);
    }

    /** Old input is flashed into the session, so the session source covers it. */
    public function test_a_value_carried_only_by_flashed_old_input_is_removed_from_the_message(): void
    {
        $this->bindRequest(HttpRequest::create('/x', 'GET'), ['_old_input' => ['nmi_card_number' => self::CARD]]);

        $this->tracker()->handle(new \RuntimeException('failed ' . self::CARD));

        $this->assertStringNotContainsString(self::CARD, $this->reported['exception']['exception']);
    }

    public function test_a_secret_sent_in_a_nested_array_is_removed_from_the_message(): void
    {
        $request = HttpRequest::create('/store-a/checkout', 'POST', ['payment' => ['stripe_secret_key' => self::SECRET, 'amount' => '12.50']]);
        $this->bindRequest($request);

        $this->tracker()->handle(new \RuntimeException('gateway said: bad key ' . self::SECRET));

        $payload = $this->payload();

        $this->assertAbsent([self::SECRET], $payload, 'nested secret echoed in a message');
        $this->assertSame('12.50', $this->reported['exception']['storage']['PARAMETERS']['payment']['amount'], 'a harmless nested value must survive');
    }

    /** The CHILD key is innocent; the PARENT is a secret, so everything under it is. */
    public function test_a_value_under_a_secret_parent_is_removed_whatever_its_own_key(): void
    {
        $this->bindRequest(HttpRequest::create('/x', 'POST', ['card' => ['holder_ref' => self::CARD, 'brand' => 'visa']]));

        $this->tracker()->handle(new \RuntimeException('declined ' . self::CARD));

        $this->assertStringNotContainsString(self::CARD, $this->reported['exception']['exception']);
    }

    /** A value shorter than the minimum would scrub every occurrence of a short common string; it is deliberately left alone. */
    public function test_a_short_value_under_a_secret_key_does_not_scrub_ordinary_words(): void
    {
        $request = HttpRequest::create('/store-a/checkout', 'POST', ['pin' => 'a']);
        $this->bindRequest($request);

        $this->tracker()->handle(new \RuntimeException('a banana'));

        $this->assertSame('a banana', $this->reported['exception']['exception']);
    }

    // =========================================================================================
    //  THE USER
    // =========================================================================================

    public function test_the_signed_in_user_is_reported_as_an_id_and_a_type_not_as_the_model(): void
    {
        // The GoogleAuthentication module's migration adds this column in production (no WorkDo module loads under test), so the
        // fixture adds it the same way; toArray() would carry it, hidden only if the model said so.
        if (! Schema::hasColumn('users', 'google2fa_secret')) {
            Schema::table('users', fn ($table) => $table->text('google2fa_secret')->nullable());
        }

        $user = User::factory()->create([
            'type' => 'admin',
            'email' => self::USER_EMAIL,
            'google2fa_secret' => self::USER_SECRET,
        ]);
        Auth::guard('web')->setUser($user);
        $this->actingAs($user, 'web');
        $this->bindRequest(HttpRequest::create('/dashboard', 'GET'));

        $this->tracker()->handle(new \RuntimeException('as a user'));

        $payload = $this->payload();

        $this->assertAbsent([self::USER_SECRET, self::USER_EMAIL, (string) $user->password], $payload, 'signed-in user');
        $this->assertSame((int) $user->id, (int) $this->reported['user']['id'], 'positive control: the user is still identified');
        $this->assertSame('admin', $this->reported['user']['type']);
        $this->assertSame(['id', 'type', 'created_by'], array_keys($this->reported['user']));
    }

    public function test_the_user_model_is_larabugable(): void
    {
        $this->assertInstanceOf(\LaraBug\Concerns\Larabugable::class, new User());
    }

    // =========================================================================================
    //  THE BLACKLIST: every entry earns its place
    // =========================================================================================

    /** @return array<string, array{0: string}> */
    public static function secretKeys(): array
    {
        $keys = [
            // pre-existing entries
            'authorization', 'password', 'password_confirmation', 'api_token', 'verification_code', 'credit_card_number', 'cardToken', 'cvv',
            'cvv_code', 'iban', 'email',
            // added by P1-SEC-14
            'cookie', 'Cookie', 'laravel_session', 'session_id', 'remember_web_59ba36addc2b2f9401580f014c7f58ea4e30989d', 'remember_token',
            'stripe_secret_key', 'google2fa_secret', 'client_secret', 'razorpay_api_key', 'public_key', 'private_key',
            'nmi_card_number', 'cardNumber', 'PowerTranz_card_number', 'cc_number', 'cc_cvv', 'card_holder', 'exp_month', 'exp_year',
            'expiry', 'expiration', 'expiry_date', 'otp', 'login_otp', 'pin', 'user_pin', 'signature', 'x_signature', '_csrf', 'XSRF-TOKEN',
            'bearer', 'login_web_59ba36addc2b2f9401580f014c7f58ea4e30989d', 'cc_holder', 'account_number',
        ];

        return array_combine($keys, array_map(fn ($key) => [$key], $keys));
    }

    #[DataProvider('secretKeys')]
    public function test_the_key_is_filtered_by_the_real_filter(string $key): void
    {
        $filtered = $this->tracker()->filterVariables([$key => 'VALUE-SENTINEL-' . md5($key), 'harmless_field' => 'kept']);

        $this->assertSame('***', $filtered[$key], "'{$key}' reached the tracker unfiltered.");
        $this->assertSame('kept', $filtered['harmless_field']);
    }

    /** Keys the application's own forms use that are NOT secrets must not vanish from a report. */
    public function test_ordinary_diagnostic_keys_survive_the_filter(): void
    {
        $filtered = $this->tracker()->filterVariables(['page' => '2', 'sort' => 'asc', 'store_id' => '7', 'product_id' => '9', 'qty' => '1']);

        $this->assertSame(['page' => '2', 'sort' => 'asc', 'store_id' => '7', 'product_id' => '9', 'qty' => '1'], $filtered);
    }

    // =========================================================================================
    //  THE JAVASCRIPT-REPORT ROUTE
    // =========================================================================================

    /**
     * Premise for the next two tests: the package's unauthenticated route is live in this application.
     */
    public function test_the_package_javascript_route_is_registered_and_unauthenticated(): void
    {
        $route = $this->app['router']->getRoutes()->match(HttpRequest::create('/larabug-api/javascript-report', 'POST'));

        $this->assertSame('larabug-api/javascript-report', $route->uri());

        // The claim is "NO AUTH middleware" — the route is deliberately unauthenticated. Laravel 12's
        // default `api` middleware group applies a `throttle:*` rate limiter (here `throttle:60,1`),
        // which is rate-limiting, NOT authentication — and rate-limiting a public route is hardening,
        // not a weakening. Exclude it alongside web/api; anything else (auth, auth:api, verified, …)
        // still remains and still fails this assertion.
        $nonAuth = array_values(array_filter(
            $route->gatherMiddleware(),
            static fn ($m) => !in_array($m, ['web', 'api'], true) && !str_starts_with((string) $m, 'throttle:')
        ));
        $this->assertSame([], $nonAuth, 'no auth middleware is on the route');
    }

    /**
     * `LaraBug::handle(..., 'javascript', ...)` runs `file($data['file'])` on a path taken from the request body, and posts the lines around
     * `line` to the tracker. Anyone can POST it. The application has no JavaScript client that calls it.
     */
    public function test_an_anonymous_javascript_report_cannot_make_the_server_read_a_file_and_post_it(): void
    {
        $secretFile = tempnam(sys_get_temp_dir(), 'larabug');
        file_put_contents($secretFile, "line one\nDB_PASSWORD=FILE-SENTINEL-88231\nline three\n");

        try {
            $tracker = $this->tracker();
            $this->app->instance('larabug', $tracker);

            $response = $this->postJson('/larabug-api/javascript-report', [
                'message' => 'js error',
                'file' => $secretFile,
                'line' => 2,
                'stack' => 'at x',
                'url' => 'https://example.test/',
            ]);

            $sent = $this->reported === null ? '' : serialize($this->reported);

            $this->assertStringNotContainsString('FILE-SENTINEL-88231', $sent,
                'An anonymous POST made the server read a local file and hand its lines to the third-party tracker.');
            $this->assertContains($response->getStatusCode(), [200, 404], 'the route must not 500 for the caller');
        } finally {
            @unlink($secretFile);
        }
    }

    public function test_a_javascript_report_with_a_url_as_the_file_makes_no_outbound_read(): void
    {
        $tracker = $this->tracker();

        $result = $tracker->handle(new \ErrorException('x'), 'javascript', [
            'file' => 'http://127.0.0.1:9/never',
            'line' => 1,
            'message' => 'x',
            'stack' => 'y',
            'url' => 'https://example.test/',
        ]);

        $this->assertFalse($result, 'a javascript report is refused outright');
        $this->assertNull($this->reported, 'and nothing is posted');
    }

    // =========================================================================================
    //  THE UNKEYED INSTANCE
    // =========================================================================================

    /**
     * WHAT THE SCRUBBER CANNOT REACH.  P1-SEC-14 acceptance 3.
     *
     * `LaraBug\Http\Client::report()` POSTs to config('larabug.server') -- by default
     * https://www.larabug.com/api/log, a third party -- with `Authorization: Bearer ` and an empty
     * `project` when LB_KEY and LB_PROJECT_KEY are unset. It checks neither. Everything above
     * removes values the REQUEST carried; the payload still holds `executor` (the source lines
     * either side of the throw, verbatim), the trace, the file, the line and the class. None of
     * those is a request variable, so no key-name glob can touch them.
     *
     * So an unkeyed production instance would ship this application's own source and stack traces
     * outbound on every reported exception, to an account nobody owns. `.env` is not in this
     * repository, so whether production is keyed stays the owner's to answer -- this gate is what
     * makes the unanswered half harmless rather than unknown.
     */
    public function test_an_unkeyed_tracker_posts_nothing_at_all(): void
    {
        $this->bindRequest(HttpRequest::create('/x', 'GET'));
        config(['larabug.login_key' => '', 'larabug.project_key' => '']);

        $result = $this->tracker()->handle(new \LogicException('would have gone out'));

        $this->assertFalse($result, 'An unkeyed tracker still reported.');
        $this->assertNull($this->reported, 'An unkeyed instance posted the exception to the tracker.');
    }

    /**
     * THE OWNER'S DECISION, ASSERTED: A KEYED ACCOUNT IS NOT CONSENT TO TRANSMIT.
     *
     * P1-SEC-14's owner decision is that outbound reporting stays disabled until the sensitive-data
     * protection has been verified against a real payload. The gate above it -- "is there an account
     * at all" -- is a different question, and relying on it alone would mean that restoring the keys
     * for any reason silently resumes sending to a third party.
     *
     * Driven with a FULLY CONFIGURED account, because an unkeyed one would refuse for the other
     * reason and prove nothing about this one.
     */
    public function test_a_keyed_account_still_posts_nothing_while_outbound_is_disabled(): void
    {
        $this->bindRequest(HttpRequest::create('/x', 'GET'));
        $this->enableTracker();
        config(['larabug.outbound_enabled' => false]);

        $this->assertTrue(\App\Services\ScrubbedLaraBug::isConfigured(),
            'Premise: the account IS configured, so a refusal below can only be the outbound switch.');

        $result = $this->tracker()->handle(new \LogicException('would have gone out'));

        $this->assertFalse($result, 'a keyed tracker reported while outbound reporting is disabled');
        $this->assertNull($this->reported, 'a keyed instance transmitted while outbound is disabled');
    }

    /**
     * AND IF THE KEY IS MISSING ENTIRELY, THE GATE STILL REFUSES -- the in-code default, which a
     * removal check found untested.
     *
     * THIS IS NOT A HYPOTHETICAL. `php artisan config:cache` writes a single compiled array, so a
     * deployment still running a cache built BEFORE this change has no `outbound_enabled` key at
     * all. `config()`'s own default is then the only thing deciding, and the whole protection would
     * rest on an argument nothing asserts. Measured: flipping that default to `true` passed every
     * other test in this file.
     */
    public function test_a_missing_outbound_key_is_treated_as_disabled(): void
    {
        $this->bindRequest(HttpRequest::create('/x', 'GET'));
        $this->enableTracker();

        /*
         * GENUINELY REMOVED, not set to null. Laravel's config `Repository::offsetUnset()` calls
         * `set($key, null)` -- it does NOT forget the key -- so the first cut of this test left an
         * EXISTING null, which `(bool)` turns into false all by itself. The in-code default was
         * therefore never consulted and the mutant that flips it survived. The whole `larabug` array
         * is rewritten without the key instead, which is the shape a config cache built before this
         * switch existed really has.
         */
        $larabug = config('larabug');
        unset($larabug['outbound_enabled']);
        config(['larabug' => $larabug]);

        $this->assertFalse(array_key_exists('outbound_enabled', (array) config('larabug')),
            'Premise: the key really is ABSENT (not null), so the in-code default is what decides.');

        $this->assertFalse(\App\Services\ScrubbedLaraBug::mayReportOutbound(),
            'a deployment whose config predates the outbound switch would transmit. The in-code '
            . 'default must fail CLOSED.');
        $this->assertFalse($this->tracker()->handle(new \LogicException('would have gone out')));
        $this->assertNull($this->reported);
    }

    /**
     * AND THE SHIPPED DEFAULT IS OFF. Asserted against the config file as it stands rather than
     * against the test fixture, because the fixture deliberately turns it on.
     */
    public function test_outbound_reporting_is_off_unless_explicitly_enabled(): void
    {
        $shipped = require base_path('config/larabug.php');

        $this->assertArrayHasKey('outbound_enabled', $shipped,
            'config/larabug.php no longer carries the outbound switch at all.');
        $this->assertFalse($shipped['outbound_enabled'],
            'outbound LaraBug reporting is enabled by default. The owner\'s P1-SEC-14 decision is '
            . 'that it stays off until the sensitive-data protection is verified, so the DEFAULT '
            . 'must be off and enabling it must be a deliberate per-deployment act.');
    }

    /**
     * LOCAL ERROR LOGGING SURVIVES, which is the half of the decision that is easy to break by
     * "fixing" this with a channel removal instead.
     *
     * KEYED ON THE PROPERTY AND NOT ON A CHANNEL NAME, since 2026-12-06, because the name version
     * reported a lost error record where there was none. It asserted that `single` is one of the
     * stack's channels; `P01-F7` (`5262daba7`) changed the stack to `['daily', 'larabug']` so that
     * the log ROTATES, and the test then said "the stack channel no longer writes locally, so
     * disabling outbound reporting has lost the error record" -- against a change that writes to
     * the same `storage_path('logs/laravel.log')` and keeps thirty days of it, i.e. strictly MORE
     * of the record than before, not less.
     *
     * The claim this case exists to defend is that the stack still writes to a local file. A
     * channel name is not that claim; it is one spelling of it, and the two legitimate local-file
     * drivers Laravel ships are `single` and `daily`. So the driver and the path are asserted
     * instead, and a future change to rotation, retention or the channel's name cannot make this
     * announce a data-loss defect that has not happened. Removing local logging altogether still
     * reddens it, which is the thing it is for.
     */
    public function test_the_local_log_channel_is_untouched_by_the_outbound_decision(): void
    {
        $stack = (array) config('logging.channels.stack.channels');

        $this->assertNotEmpty($stack, 'the stack channel has no channels at all.');

        $localFileChannels = [];

        foreach ($stack as $channel) {
            $driver = config('logging.channels.' . $channel . '.driver');
            $path = config('logging.channels.' . $channel . '.path');

            if (in_array($driver, ['single', 'daily'], true) && is_string($path) && $path !== '') {
                $localFileChannels[$channel] = $path;
            }
        }

        $this->assertNotSame([], $localFileChannels,
            'no channel in the stack writes to a local file, so disabling outbound reporting has '
            . 'lost the error record instead of merely not transmitting it. The stack is: '
            . implode(', ', array_map('strval', $stack)));
    }

    /** Either key alone is not an account: both must be present. */
    public function test_half_a_configuration_is_not_a_configuration(): void
    {
        $this->bindRequest(HttpRequest::create('/x', 'GET'));

        foreach ([['FIXTURE-LB-KEY', ''], ['', 'FIXTURE-LB-PROJECT'], ['   ', '   ']] as [$login, $project]) {
            $this->reported = null;
            config(['larabug.login_key' => $login, 'larabug.project_key' => $project]);

            $this->assertFalse($this->tracker()->handle(new \LogicException('x')),
                "login_key='{$login}' project_key='{$project}' was treated as a configured account.");
            $this->assertNull($this->reported);
        }
    }

    /**
     * And the payload a KEYED instance posts really does carry the source lines -- the premise for
     * the two above. Without this, "nothing is posted" could be true because nothing interesting
     * was ever in the payload.
     */
    public function test_a_keyed_instance_posts_the_source_lines_which_is_why_the_gate_matters(): void
    {
        $this->bindRequest(HttpRequest::create('/x', 'GET'));

        $this->tracker()->handle(new \LogicException('keyed'));

        $this->assertNotNull($this->reported);
        $this->assertNotEmpty($this->reported['exception']['executor'] ?? [],
            'The payload carries no source lines, so this test file\'s premise for the key gate is wrong.');
        $this->assertStringContainsString('LaraBugPayloadTest.php', (string) ($this->reported['exception']['file'] ?? ''));
    }

    /** Positive control for the two above: an ordinary PHP exception report still goes out through the same instance. */
    public function test_a_php_exception_report_still_goes_out(): void
    {
        $this->bindRequest(HttpRequest::create('/x', 'GET'));

        $this->tracker()->handle(new \LogicException('still works'));

        $this->assertSame('still works', $this->reported['exception']['exception']);
        $this->assertSame(\LogicException::class, $this->reported['exception']['class']);
    }

    /**
     * P1-SEC-14 carried onto larabug's CVE scanner. larabug 3.8.x (pulled by the Laravel-12 upgrade,
     * up from 3.1 which had no such feature) ships a CVE scanner that is ON by default in the PACKAGE
     * config (`cve.enabled => true`, `cve.trigger => 'both'`), merged in via mergeConfigFrom(). Left
     * at its default it sends this application's composer.lock to larabug's server DAILY (the
     * `larabug:scan` scheduled command) AND after every request (the request-piggyback terminating
     * callback) -- outbound egress of our dependency inventory, which the outbound gate keeps off for
     * this package. `config/larabug.php` disables it; this asserts the gate so a future larabug bump
     * that re-enables it fails here instead of silently phoning home.
     */
    public function test_the_larabug_cve_scanner_is_disabled_and_not_scheduled(): void
    {
        $this->assertFalse((bool) config('larabug.cve.enabled'),
            'larabug CVE scanning is enabled: it sends composer.lock to larabug and breaks the P1-SEC-14 outbound gate.');

        foreach (app(\Illuminate\Console\Scheduling\Schedule::class)->events() as $event) {
            $summary = (string) ($event->command ?? $event->getSummaryForDisplay());
            $this->assertStringNotContainsString('larabug:scan', $summary,
                'larabug:scan is scheduled, so the CVE scanner phones home despite the P1-SEC-14 outbound gate.');
        }
    }
}
