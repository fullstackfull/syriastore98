<?php

namespace Tests\Feature\Operations;

use App\Models\EmailTemplate;
use App\Models\Order;
use App\Models\Store;
use App\Models\User;
use App\Models\Utility;
use App\Services\OtpTransport;
use App\Services\PaymentVerificationResult;
use App\Services\PaymentVerificationService;
use App\Services\PlatformIntegrationFailureLog;
use App\Services\SaasOperationsProbe;
use App\Services\SaasPlatformOperations;
use App\Services\SafeRemoteFetch;
use App\Services\SafeWebhook;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\StripsSourceComments;

/**
 * OPS-001 — THE OTHER INTEGRATION RAILS NOW RECORD A FAILURE TOO.
 * =================================================================================================
 *
 * `GAP-368` closed the PAYMENT-START rail on 2026-12-01 and named what it did not cover, in the
 * requirement row's own words: *"(i) mail and SMS record no failure of their own … (ii)
 * `PaymentVerificationService::recordVerification()` still writes its record to the SESSION, which
 * is gone at end of request, so a failed VERIFICATION leaves nothing; (iii) a provider that fails
 * after the payment started — a callback or a webhook — is not recorded."*
 *
 * ──────────────────────────────────────────────────────────────────────────────────────────────────
 * THE DEFERRAL'S PREMISE WAS WRONG IN THE SAME WAY, AND IT IS WORTH SAYING TWICE
 * ──────────────────────────────────────────────────────────────────────────────────────────────────
 *
 * `GAP-368` was first deferred because it *"means editing the five `*PaymentController` return
 * points"*, and that was false: a funnel already existed. `OPS-001`'s next action then said the
 * remaining work *"has no shared funnel to sit in and so is genuinely the five-return-point shape
 * `GAP-368` wrongly attributed to the payment rail"*. **That is the same error one rail further
 * out.** Measured by census over `app/` with comments stripped, 2026-12-05:
 *
 *   * `Utility::sendEmailTemplate()` — **49** call sites in `app/`, and the function holds the only
 *     two `catch` blocks that answer a failed send. Two record calls reach all 49.
 *   * `Utility::send_twilio_msg()` — **4** call sites, one `catch`.
 *   * `OtpTransport::post()` — **4** call sites, and the class's own docblock calls itself *"the
 *     ONE place a merchant-configured OTP provider URL becomes a network request"*.
 *   * `PaymentVerificationService::recordVerification()` — **6** call sites, and its
 *     `! $result->isVerified()` early return is the single answer to a verification that failed.
 *     **FIVE UNTIL 2026-12-14**, when the storefront `paypal` arm took its sandbox-only capture
 *     (`GAP-483`) and recorded the verdict from `PaymentController::paypalCaptureOutcome()`. The
 *     FUNNEL property is what this row claims and it is UNCHANGED: the sixth site hands the result
 *     over rather than branching on it, so the early return still answers for all six. **The lane
 *     that added the site ran `tests/Feature/Commerce` and four Unit directories and never this
 *     suite, so the red landed on the integrator two merges later** — the recorded cost of a
 *     per-slice test set, arriving in the census built to stop the claim decaying.
 *
 * So the four remaining rails are **63 call sites behind four single points**, and the reason the
 * handover read otherwise is the same one `GAP-368` recorded: the shape was reasoned from the call
 * sites rather than from the funnel. The counts are asserted below so the claim cannot decay.
 *
 * ──────────────────────────────────────────────────────────────────────────────────────────────────
 * WHY A REASON FROM A DECLARED SET, AND NOT THE CALLER'S OWN STRING
 * ──────────────────────────────────────────────────────────────────────────────────────────────────
 *
 * The payment rail's reason is `get_class($e)` — code identity by construction, so no provider
 * payload can reach the column. Two of the new rails have NO exception to name: `OtpTransport`
 * answers an outcome, and a verification answers a `PaymentVerificationResult` whose `reason` is
 * FREE TEXT that can hold the provider's own words. Handing that text to the writer would put
 * provider payload on a cross-tenant operator screen, which is the single thing `GAP-368`'s design
 * forbids. So `recordReason()` takes a string and stores it **only if it is one the writer
 * declares**; anything else becomes `undeclared_reason`. That is `CLAUDE.md`'s safe-set inversion:
 * the writer enumerates what is allowed instead of hunting for what is dangerous, so a reason
 * nobody thought of is caught rather than stored.
 *
 * ──────────────────────────────────────────────────────────────────────────────────────────────────
 * NO THIRD-PARTY PROVIDER IS DRIVEN. EVERY FAILURE IS REFUSED BEFORE THE OUTBOUND CALL
 * ──────────────────────────────────────────────────────────────────────────────────────────────────
 *
 * This container has outbound egress through a proxy, and a document claiming otherwise once caused
 * a fabricated bearer token to be sent to a live payment provider. So:
 *
 *   * the mail case replaces the `Mail` facade, which throws before any transport exists;
 *   * the Twilio case hands `send_twilio_msg()` a settings array with **no `twilio_sid` key**, so
 *     PHP raises before `new Client()` is reached — `Twilio\Rest\Client` constructs happily on a
 *     bogus sid (measured), and `$client->messages->create()` is a real request to Twilio, so a
 *     "bad credential" input would have been an egress;
 *   * the OTP cases drive `SafeWebhook::transportUsing()`, the repository's own seam;
 *   * the verification cases call the funnel directly.
 *
 * Each case asserts the recorded `failure_class` or reason is the one its own input produces, so a
 * case that somehow reached a network would name a different class and fail rather than pass.
 */
final class IntegrationFailureRailsTest extends SecurityTestCase
{
    use RefreshDatabase;
    use StripsSourceComments;

    private const TABLE = 'platform_integration_failures';

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.debug' => false]);
    }

    protected function tearDown(): void
    {
        SafeRemoteFetch::resolveUsing(null);
        SafeWebhook::transportUsing(null);

        parent::tearDown();
    }

    /** @return list<array<string, mixed>> every recorded row, oldest first */
    private function rows(): array
    {
        return array_map(
            static fn ($row): array => (array) $row,
            DB::table(self::TABLE)->orderBy('id')->get()->all()
        );
    }

    /** @return list<array<string, mixed>> */
    private function rowsOfKind(string $kind): array
    {
        return array_values(array_filter($this->rows(), static fn (array $r): bool => $r['kind'] === $kind));
    }

    /*
     * =============================================================================================
     * (i) THE MAIL RAIL
     * =============================================================================================
     */

    /**
     * A mail fixture the host path can actually send through: the platform catalogue seeded, the
     * merchant's own `user_email_templates` row switched on, and every cache flushed between the
     * raw writes and the Eloquent reads (`CLAUDE.md`: a raw write leaves `Cachable` reads serving
     * the pre-write row for the rest of the test).
     *
     * @return array{0: User, 1: Store}
     */
    private function mailFixture(): array
    {
        $admin = $this->makePlatformAdmin();
        $this->actingAs($admin);
        Utility::defaultEmail();

        [$merchant, $store] = $this->makeTenant();
        Utility::userDefaultData($merchant->id);

        Cache::flush();
        (new EmailTemplate)->flushCache();

        $template = EmailTemplate::where('name', 'LIKE', 'Order Created')->first();
        $this->assertNotNull($template, 'premise: the platform mail catalogue was not seeded');

        DB::table('user_email_templates')
            ->where('user_id', $merchant->id)
            ->where('template_id', $template->id)
            ->update(['is_active' => 1]);

        /*
         * THE MERCHANT'S MAIL SETTINGS, SEEDED, AND THE REASON IS A PRE-EXISTING DEFECT RATHER THAN
         * A FIXTURE CONVENIENCE — measured while building this slice, 2026-12-05.
         *
         * `Utility::sendEmailTemplate()` reads `$setting['MAIL_DRIVER']` … `$setting['MAIL_PASSWORD']`
         * directly out of `getAdminAllSetting($owner->id)`, which returns ONLY the rows that exist
         * (`Setting::where('created_by', …)->where('store_id', …)->pluck('value', 'name')`). For a
         * merchant with no mail rows the array is EMPTY, so the first of those eight reads raises an
         * undefined-index warning — an `ErrorException` inside the method's own try — and the send is
         * never attempted at all. Measured: with no rows seeded, the row this rail records names
         * `ErrorException`, not the transport's exception.
         *
         * That is reported as a finding and NOT fixed here: it is mail behaviour on an order path,
         * not observability, and the eight reads would have to become `?? ''` or the defaults array
         * at `Utility.php`'s top would have to be consulted — a change to what a merchant's mail is
         * configured with. What it means for THIS test is that the configuration failure must be
         * cleared before the TRANSPORT failure is reachable, or the case would assert the record
         * works while never having reached a mailer.
         */
        foreach ([
            'MAIL_DRIVER' => 'smtp',
            'MAIL_HOST' => 'mail.example.test',
            'MAIL_PORT' => '587',
            'MAIL_ENCRYPTION' => 'tls',
            'MAIL_USERNAME' => 'fixture',
            'MAIL_PASSWORD' => 'fixture',
            'MAIL_FROM_ADDRESS' => 'noreply@example.test',
            'MAIL_FROM_NAME' => 'Fixture',
        ] as $name => $value) {
            \App\Models\Setting::create([
                'name' => $name,
                'value' => $value,
                'created_by' => $merchant->id,
                'store_id' => $merchant->current_store,
            ]);
        }

        Cache::flush();
        (new EmailTemplate)->flushCache();
        (new \App\Models\Setting)->flushCache();

        return [$merchant, $store];
    }

    public function test_a_mail_send_that_throws_leaves_a_mail_kind_row_naming_the_mailer(): void
    {
        [$merchant, $store] = $this->mailFixture();

        Mail::shouldReceive('to')->andThrow(new MailRailSentinelException('smtp said no'));

        $answer = Utility::sendEmailTemplate('Order Created', 'shopper@x.test', ['order_id' => 1], $merchant, $store, null);

        $rows = $this->rowsOfKind(PlatformIntegrationFailureLog::KIND_MAIL);

        $this->assertCount(1, $rows, 'a mail send that threw left no durable record, which is OPS-001 (i)');
        $this->assertSame(
            MailRailSentinelException::class,
            $rows[0]['failure_class'],
            'the recorded reason is not the exception this case threw, so something else failed and the case proves nothing'
        );
        $this->assertSame(
            config('mail.default'),
            $rows[0]['integration'],
            'the mail rail must name the mailer that failed, as the gateway rail names the gateway'
        );

        $this->assertFalse($answer['is_success'], 'premise: the caller must still be told the send failed');
    }

    /**
     * THE SECOND MAIL CATCH, DRIVEN TOO — because the funnel has TWO and they are not the same code.
     *
     * `Utility::sendEmailTemplate()` branches on whether it was handed an order: the `$order !=
     * null` arm calls `replaceVariables()` and decrypts the order id, the `$order == null` arm
     * calls `replaceVariable()`. Each arm has its OWN `try`/`catch`, so each needs its own record
     * call, and the first version of this test file drove only the second arm. Measured by mutation:
     * removing the record from the arm this case drives left every other case in this file GREEN,
     * and only the declared-count census reddened — a census is a real guard but it proves a
     * spelling, not a behaviour, and the two arms are the shape where that distinction bites.
     */
    public function test_the_order_arm_of_the_mail_funnel_records_its_failure_too(): void
    {
        [$merchant, $store] = $this->mailFixture();

        Mail::shouldReceive('to')->andThrow(new MailRailSentinelException('smtp said no'));

        /*
         * A REAL ORDER, AND AN ENCRYPTED ID, because the arm decrypts what it is given.
         * `CLAUDE.md`: `Crypt::encrypt()` here is an ENCODING and not a control — `APP_KEY` is in
         * git history — which is why passing one in a fixture is honest rather than a shortcut.
         */
        $order = Order::create([
            'order_id' => $this->uniqueFixtureRef(),
            'store_id' => $store->id,
            'customer_id' => 0,
            'price' => 100,
            'payment_type' => 'cod',
            'payment_status' => 'Pending',
            'created_by' => $merchant->id,
        ]);

        $answer = Utility::sendEmailTemplate(
            'Order Created',
            'shopper@x.test',
            ['order_id' => $order->order_id],
            $merchant,
            $store,
            Crypt::encrypt($order->id)
        );

        $rows = $this->rowsOfKind(PlatformIntegrationFailureLog::KIND_MAIL);

        $this->assertCount(1, $rows, 'the order arm of the mail funnel records no failure');
        $this->assertSame(
            MailRailSentinelException::class,
            $rows[0]['failure_class'],
            'the recorded reason is not this case\'s exception, so the order arm was not the code that ran'
        );

        $this->assertFalse($answer['is_success'], 'premise: the caller must still be told the send failed');
    }

    /**
     * THE PROVIDER'S WORDS MUST NOT REACH THE ROW, for the reason the payment rail records: these
     * rows render on a cross-tenant operator screen and a transport message can carry a credential.
     */
    public function test_a_mail_failure_row_carries_no_provider_message(): void
    {
        [$merchant, $store] = $this->mailFixture();

        $secret = 'SG.live_key_0123456789';

        Mail::shouldReceive('to')->andThrow(new MailRailSentinelException('auth failed for ' . $secret));

        Utility::sendEmailTemplate('Order Created', 'shopper@x.test', ['order_id' => 1], $merchant, $store, null);

        $rows = $this->rowsOfKind(PlatformIntegrationFailureLog::KIND_MAIL);
        $this->assertCount(1, $rows, 'premise: nothing was recorded, so there is no row to inspect');

        foreach ($rows[0] as $column => $value) {
            $this->assertStringNotContainsString(
                $secret,
                (string) $value,
                "the mail failure row leaked the transport message in column {$column}"
            );
        }
    }

    /**
     * RECORDING MUST NOT CHANGE THE ANSWER. The caller of the mail funnel reads `is_success` and
     * `error`; a change there is a user-visible change on an order path.
     */
    public function test_recording_the_mail_failure_does_not_change_the_callers_answer(): void
    {
        [$merchant, $store] = $this->mailFixture();

        Mail::shouldReceive('to')->andThrow(new MailRailSentinelException('x'));

        $answer = Utility::sendEmailTemplate('Order Created', 'shopper@x.test', ['order_id' => 1], $merchant, $store, null);

        $this->assertSame(
            ['is_success' => false, 'error' => __('E-Mail has been not sent due to SMTP configuration')],
            $answer,
            'the mail funnel\'s answer changed shape, which every one of its 49 call sites reads'
        );
    }

    /*
     * =============================================================================================
     * (i) THE SMS RAIL — TWILIO
     * =============================================================================================
     */

    public function test_a_twilio_send_that_fails_leaves_an_sms_kind_row_naming_twilio(): void
    {
        /*
         * NO `twilio_sid` KEY. PHP raises on the undefined index, which Laravel's error handler
         * turns into an `ErrorException` INSIDE the method's own try — so the failure is answered
         * before `new Client()` and long before any request to Twilio. See the class docblock.
         */
        $returned = Utility::send_twilio_msg('+10000000000', 'hello', []);

        $rows = $this->rowsOfKind(PlatformIntegrationFailureLog::KIND_SMS);

        $this->assertCount(1, $rows, 'a failed SMS send left no durable record, which is OPS-001 (i)');
        $this->assertSame('twilio', $rows[0]['integration']);
        $this->assertSame(
            \ErrorException::class,
            $rows[0]['failure_class'],
            'the recorded reason is not the error this case produced — if it names a Twilio or cURL class, '
            . 'the case reached the network and must be rewritten, never re-pointed'
        );

        $this->assertInstanceOf(
            \Throwable::class,
            $returned,
            'premise: send_twilio_msg must still return the throwable to its caller'
        );
    }

    /*
     * =============================================================================================
     * (i) THE SMS RAIL — A MERCHANT'S OWN OTP PROVIDER
     * =============================================================================================
     */

    private function otpSeam(?int $httpStatus, $body): void
    {
        SafeRemoteFetch::resolveUsing(static fn (string $host): array => match ($host) {
            'sms.example.test' => ['93.184.216.34'],
            'internal.example.test' => ['10.0.0.5'],
            default => [],
        });

        SafeWebhook::transportUsing(static function (string $url, array $options) use ($httpStatus, $body) {
            return $httpStatus === null ? $body : ['body' => $body, 'status' => $httpStatus];
        });
    }

    public function test_a_refused_otp_address_is_recorded_without_the_merchants_url(): void
    {
        $this->otpSeam(200, json_encode(['status' => 200]));

        $sent = OtpTransport::post('https://internal.example.test', '/api/send/sms', []);

        $this->assertSame(OtpTransport::REFUSED, $sent['outcome'], 'premise: the address was not refused');

        $rows = $this->rowsOfKind(PlatformIntegrationFailureLog::KIND_SMS);

        $this->assertCount(1, $rows, 'a refused OTP destination left no durable record');
        $this->assertSame(PlatformIntegrationFailureLog::REASON_OTP_ADDRESS_REFUSED, $rows[0]['failure_class']);

        foreach ($rows[0] as $column => $value) {
            $this->assertStringNotContainsString(
                'internal.example.test',
                (string) $value,
                "the OTP failure row stored the merchant's own provider address in column {$column}"
            );
        }
    }

    public function test_an_otp_transport_failure_is_recorded_as_its_own_reason(): void
    {
        $this->otpSeam(0, false);

        $sent = OtpTransport::post('https://sms.example.test', '/api/send/sms', []);

        $this->assertSame(OtpTransport::FAILED, $sent['outcome'], 'premise: the transport did not fail');

        $rows = $this->rowsOfKind(PlatformIntegrationFailureLog::KIND_SMS);
        $this->assertCount(1, $rows);
        $this->assertSame(PlatformIntegrationFailureLog::REASON_OTP_TRANSPORT_FAILED, $rows[0]['failure_class']);
        $this->assertSame('otp_provider', $rows[0]['integration']);
    }

    /**
     * THE PROVIDER ANSWERED AND THE SEND STILL FAILED. `OtpTransport::succeeded()` is the only
     * definition of a successful send in this codebase — HTTP 2xx *and* the provider's own
     * `status: 200` — so the record is keyed on that predicate rather than on a second copy of it.
     */
    public function test_an_otp_provider_rejection_is_recorded_as_its_own_reason(): void
    {
        $this->otpSeam(200, json_encode(['status' => 400, 'message' => 'no credits']));

        $sent = OtpTransport::post('https://sms.example.test', '/api/send/sms', []);

        $this->assertFalse(OtpTransport::succeeded($sent), 'premise: this was judged a successful send');

        $rows = $this->rowsOfKind(PlatformIntegrationFailureLog::KIND_SMS);
        $this->assertCount(1, $rows);
        $this->assertSame(PlatformIntegrationFailureLog::REASON_OTP_PROVIDER_REJECTED, $rows[0]['failure_class']);

        foreach ($rows[0] as $column => $value) {
            $this->assertStringNotContainsString('no credits', (string) $value,
                "the provider's own message reached column {$column}");
        }
    }

    /**
     * A BODY THAT IS NOT THE PROVIDER'S JSON CONTRACT IS A FAILED SEND, AND THE FIRST VERSION OF
     * THIS SLICE DID NOT RECORD IT.
     *
     * Found by reviewing my own diff rather than by a test failing: `OtpTransport::post()` has
     * FOUR returns, and three were wrapped. The fourth is the one its own comment describes as
     * *"a remote service banner arrives exactly this way"* — an HTTP 200 whose body is not JSON,
     * which `succeeded()` correctly refuses because the provider's `status` is null. It was the
     * only return where "the send failed" and "nothing was recorded" could both be true, which is
     * exactly the shape this slice exists to remove. The funnel census below now counts the
     * wrappers so a fifth return cannot arrive unwrapped.
     */
    public function test_a_provider_body_that_is_not_json_is_recorded_as_a_rejection(): void
    {
        $this->otpSeam(200, 'Welcome to nginx!');

        $sent = OtpTransport::post('https://sms.example.test', '/api/send/sms', []);

        $this->assertSame(OtpTransport::ANSWERED, $sent['outcome'], 'premise: the provider did not answer');
        $this->assertFalse(OtpTransport::succeeded($sent), 'premise: this was judged a successful send');

        $rows = $this->rowsOfKind(PlatformIntegrationFailureLog::KIND_SMS);
        $this->assertCount(1, $rows, 'a non-JSON provider body left no durable record');
        $this->assertSame(PlatformIntegrationFailureLog::REASON_OTP_PROVIDER_REJECTED, $rows[0]['failure_class']);

        foreach ($rows[0] as $column => $value) {
            $this->assertStringNotContainsString('nginx', (string) $value,
                "the remote service banner reached column {$column}, which is the oracle P1-SEC-55 closed");
        }
    }

    public function test_a_successful_otp_send_records_nothing(): void
    {
        $this->otpSeam(200, json_encode(['status' => 200, 'message' => 'queued']));

        $sent = OtpTransport::post('https://sms.example.test', '/api/send/sms', []);

        $this->assertTrue(OtpTransport::succeeded($sent), 'premise: the positive control did not succeed');
        $this->assertSame([], $this->rows(), 'a successful send recorded a failure, so every figure is inflated');
    }

    /*
     * =============================================================================================
     * (ii) + (iii) THE PAYMENT-VERIFICATION RAIL — THE LEG AFTER THE PAYMENT STARTED
     * =============================================================================================
     */

    public function test_a_rejected_verification_leaves_a_durable_row_where_it_used_to_leave_only_a_session(): void
    {
        (new PaymentVerificationService())->recordVerification(
            'Tap',
            PaymentVerificationResult::rejected('gateway says charge 42 was declined: card_declined'),
            '100.00'
        );

        $rows = $this->rowsOfKind(PlatformIntegrationFailureLog::KIND_PAYMENT_VERIFICATION);

        $this->assertCount(1, $rows, 'a failed verification still leaves nothing durable, which is OPS-001 (ii)');
        $this->assertSame(PlatformIntegrationFailureLog::REASON_VERIFICATION_REJECTED, $rows[0]['failure_class']);
        $this->assertSame(
            'tap',
            $rows[0]['integration'],
            'the payment type must be stored lower-cased, or `Tap` and `tap` become two providers on the screen'
        );
    }

    public function test_an_unverifiable_verification_is_recorded_as_its_own_reason(): void
    {
        (new PaymentVerificationService())->recordVerification(
            'stripe',
            PaymentVerificationResult::unverifiable('no shared secret configured'),
            '100.00'
        );

        $rows = $this->rowsOfKind(PlatformIntegrationFailureLog::KIND_PAYMENT_VERIFICATION);

        $this->assertCount(1, $rows);
        $this->assertSame(
            PlatformIntegrationFailureLog::REASON_VERIFICATION_UNVERIFIABLE,
            $rows[0]['failure_class'],
            '"the gateway said not paid" and "we could not establish whether it was paid" are the whole point of '
            . 'PaymentVerificationResult being a value object, so they must not collapse into one reason'
        );
    }

    /** THE RESULT'S `reason` IS FREE TEXT AND CAN CARRY THE PROVIDER'S WORDS. It must not be stored. */
    public function test_a_verification_failure_row_carries_no_provider_reason_text(): void
    {
        (new PaymentVerificationService())->recordVerification(
            'tap',
            PaymentVerificationResult::rejected('charge ch_live_0123456789 declined'),
            '100.00'
        );

        $rows = $this->rowsOfKind(PlatformIntegrationFailureLog::KIND_PAYMENT_VERIFICATION);
        $this->assertCount(1, $rows);

        foreach ($rows[0] as $column => $value) {
            $this->assertStringNotContainsString('ch_live_0123456789', (string) $value,
                "the verification row stored the provider's own reason text in column {$column}");
        }
    }

    public function test_a_verified_payment_records_no_failure(): void
    {
        $verifier = new PaymentVerificationService();

        $verifier->recordVerification('tap', PaymentVerificationResult::verified('captured'), '100.00');

        $this->assertSame([], $this->rows(), 'a successful verification recorded a failure');
        $this->assertNotNull($verifier->consumeVerification(), 'premise: the session record stopped being written');
    }

    /*
     * =============================================================================================
     * THE DECLARED-REASON SAFE SET
     * =============================================================================================
     */

    public function test_a_reason_the_writer_does_not_declare_is_stored_as_undeclared_rather_than_as_the_callers_string(): void
    {
        PlatformIntegrationFailureLog::recordReason(
            'otp_provider',
            'the provider said: key sk_live_0123456789 is revoked',
            PlatformIntegrationFailureLog::KIND_SMS
        );

        $rows = $this->rows();
        $this->assertCount(1, $rows, 'premise: nothing was written at all');

        $this->assertSame(
            PlatformIntegrationFailureLog::REASON_UNDECLARED,
            $rows[0]['failure_class'],
            'an undeclared reason was stored verbatim, so a future caller can put provider payload on the operator screen'
        );
    }

    public function test_every_declared_reason_is_accepted_verbatim(): void
    {
        foreach (PlatformIntegrationFailureLog::DECLARED_REASONS as $reason) {
            DB::table(self::TABLE)->delete();

            PlatformIntegrationFailureLog::recordReason('x', $reason, PlatformIntegrationFailureLog::KIND_SMS);

            $this->assertSame(
                $reason,
                $this->rows()[0]['failure_class'],
                "the declared reason {$reason} was not stored, so the safe set refuses its own members"
            );
        }
    }

    /*
     * =============================================================================================
     * THE RAILS ARE COUNTED SEPARATELY — the regression this slice could most easily have caused
     * =============================================================================================
     */

    private function seedRow(string $integration, string $kind, string $reason, CarbonImmutable $at): void
    {
        DB::table(self::TABLE)->insert([
            'integration' => $integration,
            'kind' => $kind,
            'failure_class' => $reason,
            'rail' => PlatformIntegrationFailureLog::RAIL_UNKNOWN,
            'user_id' => null,
            'occurred_at' => $at,
            'created_at' => $at,
            'updated_at' => $at,
        ]);
    }

    /**
     * THE PAYMENT-START FIGURE MUST NOT MOVE BECAUSE MAIL FAILED.
     *
     * `integrationFailures()` counted the WHOLE table before this slice, which was right while
     * there was one kind of row and becomes a silent corruption of a shipped figure the moment
     * there are four. An operator reading "Payment starts that failed: 7" when three of them were
     * mail would be worse off than before the rail existed.
     */
    public function test_the_payment_start_figure_counts_only_payment_gateway_rows(): void
    {
        $hour = CarbonImmutable::now()->subHour();

        $this->seedRow('aamarpay', PlatformIntegrationFailureLog::KIND_PAYMENT_GATEWAY, 'RuntimeException', $hour);
        $this->seedRow('smtp', PlatformIntegrationFailureLog::KIND_MAIL, 'RuntimeException', $hour);
        $this->seedRow('twilio', PlatformIntegrationFailureLog::KIND_SMS, 'ErrorException', $hour);
        $this->seedRow('tap', PlatformIntegrationFailureLog::KIND_PAYMENT_VERIFICATION,
            PlatformIntegrationFailureLog::REASON_VERIFICATION_REJECTED, $hour);

        $probe = new SaasOperationsProbe();

        $payments = $probe->integrationFailures(24, PlatformIntegrationFailureLog::KIND_PAYMENT_GATEWAY);

        $this->assertSame(1, $payments['since'], 'the payment-start figure is counting the other rails');
        $this->assertSame(['aamarpay' => 1], $payments['per_integration']);

        $this->assertSame(1, $probe->integrationFailures(24, PlatformIntegrationFailureLog::KIND_MAIL)['since']);
        $this->assertSame(1, $probe->integrationFailures(24, PlatformIntegrationFailureLog::KIND_SMS)['since']);
        $this->assertSame(
            1,
            $probe->integrationFailures(24, PlatformIntegrationFailureLog::KIND_PAYMENT_VERIFICATION)['since'],
        );
    }

    public function test_each_rails_window_excludes_what_is_older_than_it(): void
    {
        $this->seedRow('twilio', PlatformIntegrationFailureLog::KIND_SMS, 'ErrorException',
            CarbonImmutable::now()->subHours(2));
        $this->seedRow('twilio', PlatformIntegrationFailureLog::KIND_SMS, 'ErrorException',
            CarbonImmutable::now()->subHours(40));

        $probe = new SaasOperationsProbe();

        $this->assertSame(1, $probe->integrationFailures(24, PlatformIntegrationFailureLog::KIND_SMS)['since'],
            'the window is not applied per rail');
        $this->assertSame(2, $probe->integrationFailures(48, PlatformIntegrationFailureLog::KIND_SMS)['since']);
    }

    /**
     * THE REASON BREAKDOWN SURFACES ONLY DECLARED REASONS — finding G of the review of `d988cab8f`.
     *
     * *"`get_class()` on an ANONYMOUS class returns `class@anonymous/absolute/path/to/File.php:12$0`
     * — a server filesystem path in this column. Nothing renders the value today … it is written
     * down because a future screen that printed the class would print a host path with it."* This
     * slice is that future screen, so the reader filters to the declared set and buckets the rest.
     */
    public function test_the_reason_breakdown_never_surfaces_an_exception_class_or_a_host_path(): void
    {
        $hour = CarbonImmutable::now()->subHour();

        $this->seedRow('tap', PlatformIntegrationFailureLog::KIND_PAYMENT_VERIFICATION,
            PlatformIntegrationFailureLog::REASON_VERIFICATION_REJECTED, $hour);
        $this->seedRow('tap', PlatformIntegrationFailureLog::KIND_PAYMENT_VERIFICATION,
            'class@anonymous/home/user/app/Services/Thing.php:12$0', $hour);

        $reasons = (new SaasOperationsProbe())->integrationFailureReasons(
            24,
            PlatformIntegrationFailureLog::KIND_PAYMENT_VERIFICATION
        );

        $this->assertSame(
            [PlatformIntegrationFailureLog::REASON_VERIFICATION_REJECTED => 1, 'other' => 1],
            $reasons,
            'the reason reader surfaced a value outside its declared set, so a host path can reach the screen'
        );
    }

    /*
     * =============================================================================================
     * THE SCREEN
     * =============================================================================================
     */

    public function test_the_operator_screen_prints_each_new_rails_figure_with_its_window(): void
    {
        $hour = CarbonImmutable::now()->subHour();

        $this->seedRow('smtp', PlatformIntegrationFailureLog::KIND_MAIL, 'RuntimeException', $hour);
        $this->seedRow('twilio', PlatformIntegrationFailureLog::KIND_SMS, 'ErrorException', $hour);
        $this->seedRow('tap', PlatformIntegrationFailureLog::KIND_PAYMENT_VERIFICATION,
            PlatformIntegrationFailureLog::REASON_VERIFICATION_REJECTED, $hour);

        $operator = $this->makePlatformAdmin();

        $html = $this->actingAs($operator->fresh())->get('/platform/operations')->assertStatus(200)->getContent();

        $this->assertStringContainsString('Mail sends that failed', $html);
        $this->assertStringContainsString('SMS and WhatsApp sends that failed', $html);
        $this->assertStringContainsString('Payments that failed verification after they started', $html);

        $this->assertStringContainsString('twilio (1)', $html, 'the SMS per-provider breakdown is not on the page');
        $this->assertStringContainsString('tap (1)', $html, 'the verification per-provider breakdown is not on the page');

        $this->assertStringContainsString('the provider said it was not paid (1)', $html,
            'the reason breakdown is not on the page, so "why" is still recorded and not surfaced');
    }

    /**
     * EVERY NEW FIGURE CARRIES ITS WINDOW AND NAMES ITS QUERY — asserted on the producer, because
     * counting a phrase in the HTML would be counting the rows that already had one too.
     *
     * `CLAUDE.md`: a failure count with no window is the commonest way an operations page misleads.
     */
    public function test_every_new_integration_row_states_its_window_and_its_source(): void
    {
        $rows = [];

        foreach (SaasPlatformOperations::measure(new SaasOperationsProbe(), 24)['integrations'] as $row) {
            $rows[$row['key']] = $row;
        }

        foreach ([
            'mail_failures',
            'sms_failures',
            'sms_failures_by_provider',
            'verification_failures',
            'verification_failures_by_provider',
            'verification_failures_by_reason',
        ] as $key) {
            $this->assertArrayHasKey($key, $rows, "the producer no longer emits the {$key} row");

            $this->assertSame(
                'the last 24 hours',
                $rows[$key]['period'],
                "the {$key} figure is published without its window"
            );

            $this->assertStringContainsString(
                self::TABLE,
                (string) $rows[$key]['source'],
                "the {$key} figure does not name the query it came from, which this screen states for every other row"
            );

            $this->assertNotSame(
                '',
                trim((string) $rows[$key]['hint']),
                "the {$key} figure carries no explanation, and every figure on this screen states what it means "
                . 'and what it does not cover'
            );
        }
    }

    /** The screen must stop saying mail and SMS record nothing, and must keep saying the figure is a floor. */
    public function test_the_screen_no_longer_says_mail_and_sms_record_nothing(): void
    {
        $operator = $this->makePlatformAdmin();

        $html = $this->actingAs($operator->fresh())->get('/platform/operations')->assertStatus(200)->getContent();

        $this->assertStringNotContainsString('mail and SMS record nothing', $html,
            'the screen still claims mail and SMS record no failure, which stopped being true');

        $this->assertStringContainsString('not a complete list of integration failures', $html,
            'the screen stopped saying the failure figures are a floor, which they still are');
    }

    public function test_the_new_rows_render_in_arabic_for_an_arabic_operator(): void
    {
        $this->seedRow('twilio', PlatformIntegrationFailureLog::KIND_SMS, 'ErrorException',
            CarbonImmutable::now()->subHour());

        $operator = $this->makePlatformAdmin();
        $operator->language = 'ar';
        $operator->save();

        $html = $this->actingAs($operator->fresh())->get('/platform/operations')->assertStatus(200)->getContent();

        $this->assertStringContainsString('dir="rtl"', $html, 'premise: the document is not right-to-left');

        foreach ([
            'عمليات إرسال بريد فاشلة',
            'عمليات إرسال رسائل نصية أو واتساب فاشلة',
            'مدفوعات فشل التحقق منها بعد بدئها',
        ] as $arabic) {
            $this->assertStringContainsString($arabic, $html,
                'a new row label rendered in English for an Arabic operator');
        }
    }

    /*
     * =============================================================================================
     * THE CENSUSES THIS SLICE MOVES
     * =============================================================================================
     */

    /**
     * THE SAFE SET OF WRITERS, WIDENED DELIBERATELY AND BY NAME.
     *
     * It held exactly one member. It now holds five, one per rail plus the payment funnel, and the
     * set is spelled out so a sixth cannot appear unread. Keyed on `PlatformIntegrationFailureLog::`
     * rather than on `::record(`, because this slice adds a SECOND write method and a census keyed
     * on one spelling would have been blind to it — `CLAUDE.md`'s "the spelling nobody thought of".
     */
    public function test_every_file_that_writes_an_integration_failure_is_declared(): void
    {
        $writers = [];

        foreach ($this->phpFilesUnder(base_path('app')) as $file) {
            $relative = str_replace(base_path() . '/', '', $file);

            if ($relative === 'app/Services/PlatformIntegrationFailureLog.php') {
                continue;
            }

            $source = $this->sourceWithoutComments($relative);

            if (preg_match('/PlatformIntegrationFailureLog::record(Reason)?\s*\(/', $source)) {
                $writers[] = $relative;
            }
        }

        sort($writers);

        $this->assertSame(
            [
                'app/Models/Utility.php',
                'app/Services/OtpTransport.php',
                'app/Services/PaymentFailure.php',
                'app/Services/PaymentVerificationService.php',
            ],
            $writers,
            'the set of integration-failure writers changed; a new one must be read before it ships'
        );
    }

    /**
     * THE FOUR FUNNELS ARE STILL SINGLE POINTS, and the call-site totals behind them are declared.
     *
     * Counted per file with comments stripped, never by line. If a rail grows a second answer that
     * does not record, this reddens and somebody reads it.
     */
    public function test_each_rail_is_one_funnel_serving_its_declared_call_sites(): void
    {
        $declared = [
            'Utility::sendEmailTemplate' => ['sites' => 49, 'writes' => 2],
            'Utility::send_twilio_msg' => ['sites' => 4, 'writes' => 1],
            'OtpTransport::post' => ['sites' => 4, 'writes' => 3],
            '->recordVerification' => ['sites' => 6, 'writes' => 1],
        ];

        $sites = array_fill_keys(array_keys($declared), 0);

        foreach ($this->phpFilesUnder(base_path('app')) as $file) {
            $relative = str_replace(base_path() . '/', '', $file);
            $source = $this->sourceWithoutComments($relative);

            foreach (array_keys($declared) as $funnel) {
                $sites[$funnel] += preg_match_all('/' . preg_quote($funnel, '/') . '\s*\(/', $source);
            }
        }

        foreach ($declared as $funnel => $expected) {
            $this->assertSame(
                $expected['sites'],
                $sites[$funnel],
                "the number of call sites of {$funnel} in app/ changed; read whether the new one is funnelled"
            );
        }

        /*
         * AND THE OTP FUNNEL'S OWN WRAPPER IS COUNTED SEPARATELY FROM ITS WRITE, because the write
         * is ONE call inside `recorded()` and the coverage is however many of `post()`'s returns
         * go through it. Three of four did in the first version of this slice; the fourth was the
         * non-JSON-body return, which is the case driven above.
         */
        $otp = $this->sourceWithoutComments('app/Services/OtpTransport.php');

        $this->assertSame(
            4,
            preg_match_all('/self::recorded\s*\(/', $otp),
            'the number of `OtpTransport::post()` returns that go through the recorder changed; a return '
            . 'that skips it is a failed send that leaves nothing, which is this slice\'s whole subject'
        );

        $this->assertSame(
            4,
            preg_match_all('/\breturn self::(outcome|recorded)\s*\(/', $otp),
            'the number of returns in OtpTransport changed; read whether the new one is recorded'
        );

        foreach ([
            'app/Models/Utility.php' => 3,
            'app/Services/OtpTransport.php' => 1,
            'app/Services/PaymentVerificationService.php' => 1,
        ] as $path => $writes) {
            $this->assertSame(
                $writes,
                preg_match_all(
                    '/PlatformIntegrationFailureLog::record(Reason)?\s*\(/',
                    $this->sourceWithoutComments($path)
                ),
                "the number of failure records written in {$path} changed"
            );
        }
    }

    /** @return list<string> */
    private function phpFilesUnder(string $directory): array
    {
        $files = [];

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS)
        );

        foreach ($iterator as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                $files[] = $file->getPathname();
            }
        }

        return $files;
    }
}

/**
 * A sentinel the mail cases throw, so a recorded `failure_class` names THIS case's input and a row
 * produced by anything else — a fixture fault, a real transport — fails the assertion instead of
 * satisfying it.
 */
final class MailRailSentinelException extends \RuntimeException
{
}
